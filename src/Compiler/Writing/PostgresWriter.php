<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Writing;

use Closure;
use EugeneErg\Preparer\Expression\ArrayOf;
use EugeneErg\Preparer\Schema\Sequence;
use EugeneErg\Preparer\Compiler\Dialect\PostgresBits;
use EugeneErg\Preparer\Compiler\Dialect\PostgresStrings;
use EugeneErg\Preparer\Expression\Bits;
use EugeneErg\Preparer\Expression\Function\LockTaken;
use EugeneErg\Preparer\Expression\Function\AtTimeZone;
use EugeneErg\Preparer\Compiler\Dialect\PostgresZones;
use EugeneErg\Preparer\Compiler\Dialect\PostgresNumbers;
use EugeneErg\Preparer\Expression\Returned;
use EugeneErg\Preparer\Compiler\Dialect\PostgresSeries;
use EugeneErg\Preparer\Compiler\Plain;
use EugeneErg\Preparer\Query\Frame;
use EugeneErg\Preparer\Query\MergeCase;
use EugeneErg\Preparer\Query\Span;
use EugeneErg\Preparer\Compiler\Dialect\IntervalOrder;
use EugeneErg\Preparer\Compiler\Dialect\PostgresArrays;
use EugeneErg\Preparer\Compiler\Dialect\PostgresColumns;
use EugeneErg\Preparer\Compiler\Dialect\PostgresDates;
use EugeneErg\Preparer\Compiler\Dialect\PostgresFigures;
use EugeneErg\Preparer\Compiler\Dialect\JsonSteps;
use EugeneErg\Preparer\Compiler\Dialect\PostgresJson;
use EugeneErg\Preparer\Compiler\Dialect\PostgresRanges;
use EugeneErg\Preparer\Compiler\Dialect\PostgresSearch;
use EugeneErg\Preparer\Compiler\Dialect\PostgresSpelling;
use EugeneErg\Preparer\Compiler\Dialect\PostgresTree;
use EugeneErg\Preparer\Compiler\Dialect\PostgresUuid;
use EugeneErg\Preparer\Compiler\Dialect\Spelling;
use EugeneErg\Preparer\Compiler\Dialect\Texts;
use EugeneErg\Preparer\Compiler\Dialect\WholeMonths;
use EugeneErg\Preparer\Enum\DatePart;
use EugeneErg\Preparer\Enum\Language;
use EugeneErg\Preparer\Compiler\Dialect\Collations;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\Nulls;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Old;
use EugeneErg\Preparer\Expression\Param;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Sample;
use EugeneErg\Preparer\Source\Table;
use LogicException;

/**
 * PostgreSQL.
 *
 * @internal
 */
final class PostgresWriter extends Writer
{
    /** @param bool $questionMarks "?" instead of $1, $2…: PDO takes only "?" and numbers them itself */
    public function __construct(Spelling $spelling, bool $inline, private readonly bool $questionMarks)
    {
        parent::__construct($spelling, $inline);
    }

    protected function placeholder(int $number): string
    {
        return $this->questionMarks ? '?' : '$' . $number;
    }

    protected function sessionValue(string $name, ColumnType $type): string
    {
        // once set, it is '' and not NULL after the transaction that has set it is rolled back
        $value = "NULLIF(current_setting('$name', TRUE), '')";

        return $type->kind === TypeKind::String ? $value : 'CAST(' . $value . ' AS ' . PostgresColumns::columnType($type) . ')';
    }

    protected function procedure(string $name, array $values): string
    {
        // of names and texts there may be any; a set, an array of intervals are written by a query, too
        if (preg_match('/\bSELECT\b/', (string) preg_replace('/"(?:[^"]|"")*"|\'(?:[^\']|\'\')*\'/', '', implode(', ', $values))) === 1) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'PostgreSQL takes no query as a value of CALL: read it first, then give what it has found. A set and an array of intervals are written by a query, too.');
        }

        return parent::procedure($name, $values);
    }

    protected function givenBack(string $name, ?Plain\Value $value): string
    {
        return $value === null ? 'NULL' : $this->value($value);
    }

    protected function returned(Returned $value): string
    {
        return 'CAST(' . $this->param($value->text) . ' AS ' . PostgresColumns::columnType($value->type) . ')';
    }

    protected function atTimeZone(AtTimeZone $of, string $value, ?string $zone = null): string
    {
        return PostgresZones::at($of, $value, $zone);
    }

    protected function setVariable(string $name, ColumnType $type, string $value): string
    {
        return "SELECT set_config('$name', CAST(" . ($type->kind === TypeKind::String ? $value : "CAST($value AS " . PostgresColumns::columnType($type) . ')') . ' AS text), FALSE)';
    }

    protected function notify(string $channel, string $message): string
    {
        return 'SELECT pg_notify(' . $this->spelling->literal($channel) . ", CAST($message AS text))";
    }

    protected function castType(SqlType $type): string
    {
        if ($type === SqlType::Unknown) {
            throw new PlacementException(PlacementError::TypeUnknown, 'A column of unknown type is cast.');
        }

        return match ($type) {
            SqlType::Integer => 'integer',
            SqlType::Numeric => 'numeric',
            SqlType::Float => 'double precision',
            SqlType::String => 'text',
            SqlType::Boolean => 'boolean',
            SqlType::DateTime => 'timestamp',
            SqlType::Time => 'time',
            SqlType::Json => 'jsonb',
            SqlType::Months => 'integer',
            SqlType::Duration => 'bigint',
            SqlType::Interval => 'numeric',
            SqlType::Array => throw new \LogicException('An array is cast by arrayType().'),
            SqlType::Inet => 'inet',
            SqlType::Set => 'bigint', // its bits in queries (docs/set.md)
            SqlType::TextVector => 'tsvector',
            SqlType::Geometry => 'geometry',
            SqlType::SolidPolygon, SqlType::Path, SqlType::Segment, SqlType::Box, SqlType::Circle, SqlType::Line => 'text', // as point
            SqlType::Point => 'text', // its text in queries: point has no = nor GROUP BY of its own (docs/geometry.md)
            SqlType::Range, SqlType::MultiRange => throw new \LogicException('A range is built by its function (docs/ranges.md).'),
        };
    }

    /** PostgreSQL's own order of arrays is this one. */
    protected function arraySort(string $array, \EugeneErg\Preparer\Expression\ArrayOf $of): string
    {
        // jsonb sorts a shorter array first whatever its elements: by rows of inner arrays instead
        if ($of->nested()) {
            return PostgresArrays::sortKey($of->matrix ? PostgresArrays::matrixToJson($array, $of) : $array, $of->matrix ? $of->free() : $of);
        }

        return $array;
    }

    protected function semijoin(string $query): string
    {
        return $query;
    }

    protected function unnest(array $arrays, array $of, string $alias, array $values, string $ordinality): string
    {
        return PostgresArrays::unnest($arrays, $of, $alias, $values, $ordinality);
    }

    protected function arrayType(\EugeneErg\Preparer\Expression\ArrayOf $of): string
    {
        return PostgresArrays::type($of);
    }

    protected function arrayValue(array $elements, \EugeneErg\Preparer\Expression\ArrayOf $of): string
    {
        return PostgresArrays::value($elements, $of);
    }

    protected function divide(string $left, string $right, bool $known): string
    {
        return "CAST($left AS numeric) / $right";
    }

    protected function length(string $value): string
    {
        return "LENGTH($value)";
    }

    protected function concat(array $parts): string
    {
        return implode(' || ', $parts);
    }

    /** EXTRACT gives numeric in PostgreSQL (seconds with fractions): the whole part, as in MySQL. */
    protected function extract(DatePart $part, string $value): string
    {
        // its microseconds are with the seconds
        return $part === DatePart::Microsecond
            ? "CAST(MOD(CAST(EXTRACT(MICROSECONDS FROM $value) AS integer), 1000000) AS integer)"
            : "CAST(FLOOR(EXTRACT({$part->value} FROM $value)) AS integer)";
    }

    protected function epoch(string $value, ?bool $moment): string
    {
        return "CAST(FLOOR(EXTRACT(EPOCH FROM $value)) AS bigint)";
    }

    protected function rulesOf(Language $language): string
    {
        return Collations::postgres($language);
    }

    protected function deleteFrom(string $table, string $alias, bool $limited): string
    {
        return 'DELETE FROM ' . $table . ' AS ' . $alias;
    }

    protected function limitOffset(int|Param|null $limit, int|Param $offset): string
    {
        return ($limit === null ? '' : ' LIMIT ' . $this->rowCount($limit)) . ($offset === 0 ? '' : ' OFFSET ' . $this->rowCount($offset));
    }

    protected function values(array $rows, array $columns): array
    {
        return [
            '(VALUES ' . implode(', ', array_map(static fn (array $r): string => '(' . implode(', ', $r) . ')', $rows)) . ')',
            ' (' . implode(', ', array_map(fn (string $name): string => $this->spelling->quote($name), $columns)) . ')',
        ];
    }

    /** jsonb keeps numbers as written. */
    protected function exactJson(string $value, string $text): string
    {
        return 'CAST(' . $value . ' AS ' . $this->castType(SqlType::Json) . ')';
    }

    /**
     * to_tsvector(config, text) @@ the search of phraseto_tsquery terms (docs/search.md). One column is
     * searched as it is, for an index on to_tsvector(config, column) to serve; NULL is no match. The
     * configuration is written in, not bound: only so does the index's expression match.
     */
    protected function textMatch(array $texts, \EugeneErg\Preparer\Expression\TextSearch $search, \Closure $param, bool $columns): string
    {
        if ($search->isEmpty()) {
            return 'FALSE';
        }

        return '(' . PostgresSearch::tsVector($texts, $search->language) . ' @@ (' . PostgresSearch::tsQuery($search, $param) . ') AND '
            . (count($texts) === 1 ? $texts[0] . ' IS NOT NULL' : '(' . implode(' IS NOT NULL OR ', $texts) . ' IS NOT NULL)') . ')';
    }

    /** regexp_count from PostgreSQL 15, a count of regexp_matches below. */
    protected function textScore(array $texts, \EugeneErg\Preparer\Expression\TextSearch $search, \Closure $param, string $measure): string
    {
        if ($measure === 'rank') {
            return $search->isEmpty()
                ? 'CAST(0 AS real)'
                : 'COALESCE(ts_rank(' . PostgresSearch::tsVector($texts, $search->language) . ', (' . PostgresSearch::tsQuery($search, $param) . ')), 0)';
        }

        if ($search->language !== 'simple') {
            throw new \LogicException('occurrences() counts words as they are: a language is for search() and rank() (docs/search.md).');
        }

        $counts = [];

        foreach ($search->needed() as $words) {
            foreach ($texts as $text) {
                $pattern = $param('(?<![[:alnum:]_])' . implode('[^[:alnum:]_]+', $words) . '(?![[:alnum:]_])');
                $counts[] = $this->spelling->atLeast('15')
                    ? "COALESCE(regexp_count($text, $pattern, 1, 'i'), 0)"
                    : "(SELECT CAST(count(*) AS integer) FROM regexp_matches($text, $pattern, 'gi'))";
            }
        }

        return $counts === [] ? '0' : '(' . implode(' + ', $counts) . ')';
    }

    protected function searchSeesUncommitted(): bool
    {
        return true;
    }

    protected function vectorSearch(string $vector, \EugeneErg\Preparer\Expression\TextSearch $search, \Closure $param, bool $rank): string
    {
        if ($search->isEmpty()) {
            return $rank ? 'CAST(0 AS real)' : 'FALSE';
        }

        $query = PostgresSearch::tsQuery($search, $param);

        // AND … IS NOT NULL rather than COALESCE: a GIN index of the column still serves
        return $rank ? "COALESCE(ts_rank($vector, ($query)), 0)" : "($vector @@ ($query) AND $vector IS NOT NULL)";
    }

    /** An enum sorts in its list's order: the position in the list. */
    protected function enumSort(string $value, array $values, bool $text): string
    {
        return sprintf('array_position(ARRAY[%s]::text[], (%s)::text)', implode(', ', array_map(fn (int|float|string|bool|null $v): string => $this->spelling->literal($v), $values)), $value);
    }

    protected function nullSafeEquals(string $left, string $right): string
    {
        return "$left IS NOT DISTINCT FROM $right";
    }

    protected function withMaterialized(bool $once): string
    {
        return $once ? ' MATERIALIZED' : ' NOT MATERIALIZED';
    }

    protected function foundInside(Func $fn, ArrayOf $of, Plain\Applied $v): ?string
    {
        return $of->nested() || $of->matrix || $of->elementType() === SqlType::Json ? null : PostgresArrays::found($fn, $of, $this->value($v->arguments[0]), $this->value($v->arguments[1]));
    }

    /**
     * Its locks are of numbers, 64 bits of the name. To wait no longer than so many seconds it has a setting, that ends the
     * whole transaction; so it is tried again and again, twenty times a second.
     */
    protected function namedLock(LockTaken $lock): string
    {
        $key = 'hashtextextended(' . $this->spelling->literal($lock->lock->name) . ', 0)';

        return match (true) {
            !$lock->take => "pg_advisory_unlock($key)",
            $lock->wait === null => "(CAST(pg_advisory_lock($key) AS text) IS NOT NULL)",
            $lock->wait === 0 => "pg_try_advisory_lock($key)",
            default => "(WITH RECURSIVE tries(taken) AS (SELECT pg_try_advisory_lock($key) UNION ALL SELECT CASE WHEN CAST(pg_sleep(0.05) AS text) IS NOT NULL THEN pg_try_advisory_lock($key) END"
                . " FROM tries WHERE NOT taken AND clock_timestamp() < statement_timestamp() + $lock->wait * INTERVAL '1 second') SELECT bool_or(taken) FROM tries)",
        };
    }

    protected function nextValue(Sequence $sequence): string
    {
        $name = ($sequence->schema === null ? '' : $this->spelling->quote($sequence->schema) . '.') . $this->spelling->quote($sequence->name);

        return 'NEXTVAL(' . $this->spelling->literal($name) . ')';
    }

    protected function randomUuid(): string
    {
        return $this->spelling->atLeast('13')
            ? 'gen_random_uuid()'
            : throw new PlacementException(PlacementError::FeatureNotSupported, 'GEN_RANDOM_UUID() before PostgreSQL 13.');
    }

    /** The bytes of a text. CONVERT_TO would say it plainer, but it is not IMMUTABLE: no index and no generated column of it. */
    private static function bytesOf(string $option, string $value): string
    {
        return str_ends_with($option, 'b') ? $value : "DECODE(REPLACE($value, E'\\\\', E'\\\\\\\\'), 'escape')";
    }

    protected function uuidByTime(): string
    {
        return $this->spelling->atLeast('18') ? 'uuidv7()' : PostgresUuid::byTime($this->randomUuid());
    }

    protected function random(): string
    {
        return 'random()';
    }

    protected function call(Func $fn, ?string $option, array $args, array $types): string
    {
        if (str_starts_with($fn->value, 'range_')) {
            return PostgresRanges::call($fn, (string) $option, $args);
        }

        if (str_starts_with($fn->value, 'set_')) {
            [$a, $b] = array_pad($args, 2, 'NULL');

            return match ($fn) {
                // the bits as a signed number of 64: the 64th value's bit is the sign's
                Func::SetMask => "CAST($a AS bigint)",
                Func::SetHasAny => "(($a & $b) <> 0)",
                Func::SetHasAll => "(($a & $b) = $b)",
                Func::SetWith => "($a | $b)",
                Func::SetWithout => "($a & ~$b)",
                Func::SetCount => "bit_count(CAST($a AS bit(64)))",
                default => throw new \LogicException('Not a set function: ' . $fn->value),
            };
        }

        if (str_starts_with($fn->value, 'geo_')) {
            return PostgresFigures::geo($fn, $option, $args);
        }

        if (str_starts_with($fn->value, 'circle_') || $fn === Func::LineDistance) {
            return PostgresFigures::roundCall($fn, $option, $args);
        }

        if (str_starts_with($fn->value, 'inet_')) {
            [$a, $b] = array_pad($args, 2, 'NULL');

            return match ($fn) {
                Func::InetWithin => "($a << $b)",
                Func::InetWithinOrEquals => "($a <<= $b)",
                Func::InetOverlaps => "($a && $b)",
                Func::InetHost => "host($a)",
                Func::InetMasklen => "masklen($a)",
                Func::InetFamily => "family($a)",
                // a cidr as the inet of queries
                Func::InetNetwork => "CAST(network($a) AS inet)",
                Func::InetBroadcast => "broadcast($a)",
                Func::InetNetmask => "netmask($a)",
                Func::InetHostmask => "hostmask($a)",
                Func::InetSetMasklen => "set_masklen($a, CAST($b AS integer))",
                Func::InetPlus => "($a + CAST($b AS bigint))",
                Func::InetDistance => "($a - $b)",
                default => throw new \LogicException('Not an inet function: ' . $fn->value),
            };
        }

        if (str_starts_with($fn->value, 'array_')) {
            $parts = explode('|', (string) $option);

            if ($fn === Func::ArrayToJson || $fn === Func::ArrayFromJson) {
                $of = \EugeneErg\Preparer\Expression\ArrayOf::parse($parts[0]);

                return $fn === Func::ArrayToJson ? PostgresArrays::export($args[0], $of) : PostgresArrays::import($args[0], $of);
            }

            if ($fn === Func::ArrayCast) {
                $from = \EugeneErg\Preparer\Expression\ArrayOf::parse($parts[0]);
                $to = \EugeneErg\Preparer\Expression\ArrayOf::parse($parts[1] ?? $parts[0]);

                // a matrix and the standard's array of arrays, one into the other (docs/arrays.md)
                if ($from->matrix !== $to->matrix) {
                    return $from->matrix ? PostgresArrays::matrixToJson($args[0], $from) : PostgresArrays::jsonToMatrix($args[0], $to);
                }

                if ($from->nested()) {
                    return PostgresArrays::castJson($args[0], $from, $to);
                }
            }

            return $fn === Func::ArrayCast
                ? 'CAST(' . $args[0] . ' AS ' . PostgresArrays::element(...\EugeneErg\Preparer\Expression\ArrayOf::fromOption($parts[1] ?? $parts[0])) . '[])'
                : (PostgresArrays::call($fn, \EugeneErg\Preparer\Expression\ArrayOf::parse($parts[0]), $args) ?? throw new \LogicException('No array function ' . $fn->value));
        }

        $a = $args[0] ?? '';
        $b = $args[1] ?? '';

        return match ($fn) {
            Func::JsonGet => array_reduce(
                array_keys(array_slice($args, 1)),
                static function (string $json, int $i) use ($args, $types): string {
                    $step = $args[$i + 1];

                    if (($types[$i + 1] ?? null) !== SqlType::Integer) {
                        return "($json -> CAST($step AS text))";
                    }

                    // [0] of a number is the number itself in PostgreSQL, and [-1] is the last element: nothing, both of them
                    $counted = ctype_digit($step) || str_starts_with($step, "\0") ? '' : " AND $step >= 0";

                    return "(CASE WHEN jsonb_typeof($json) = 'array'$counted THEN $json -> CAST($step AS integer) END)";
                },
                $a,
            ),
            Func::JsonNumber => "CAST($a AS numeric)",
            Func::JsonBool => "CAST($a AS boolean)",
            Func::JsonValue => PostgresJson::jsonValue($a, JsonSteps::of($args, $types, PostgresJson::jsonOption($option)), PostgresJson::jsonOption($option)),
            Func::JsonExists => PostgresJson::jsonExists($a, JsonSteps::of($args, $types, PostgresJson::jsonOption($option)), PostgresJson::jsonOption($option)),
            Func::JsonQuery => PostgresJson::jsonQuery($a, JsonSteps::of($args, $types, PostgresJson::jsonOption($option)), PostgresJson::jsonOption($option)),
            Func::IsJson => "$a IS JSON " . strtoupper((string) $option),
            Func::JsonKind => "jsonb_typeof($a)",
            Func::JsonRemove => PostgresJson::remove($a, count($args) === 2 ? $a : $this->call(Func::JsonGet, null, array_slice($args, 0, -1), array_slice($types, 0, -1)), array_slice($args, 1), array_slice($types, 1)),
            Func::JsonStripNulls => "jsonb_strip_nulls($a)",
            Func::JsonLength => "jsonb_array_length($a)",
            Func::JsonKeys => "CASE WHEN $a IS NOT NULL THEN ARRAY(SELECT m.k FROM jsonb_object_keys($a) WITH ORDINALITY AS m (k, n) ORDER BY m.n) END",
            Func::JsonValues => "CASE WHEN $a IS NOT NULL THEN ARRAY(SELECT NULLIF(m.v, 'null') FROM jsonb_each($a) WITH ORDINALITY AS m (k, v, n) ORDER BY m.n) END",
            Func::JsonContains => "($a @> $args[1])",
            Func::JsonMerge => "($a || $args[1])",
            Func::Round, Func::Floor, Func::Ceil, Func::Truncate, Func::Exp, Func::Ln, Func::Log, Func::Root, Func::Sin, Func::Cos, Func::Tan, Func::Asin, Func::Acos, Func::Atan, Func::Atan2, Func::Degrees, Func::Radians => PostgresNumbers::call($fn, $option, $args),
            Func::Pi, Func::Gcd, Func::Lcm, Func::Factorial, Func::ToHex, Func::WidthBucket, Func::BitCount => PostgresNumbers::counted($fn, $args),
            Func::BitAnd, Func::BitOr, Func::BitXor, Func::BitNot, Func::ShiftLeft, Func::ShiftRight => PostgresBits::call($fn, $a, $b, $option === Bits::KNOWN || $this->inTable),
            Func::IsNotTrue => "($a) IS NOT TRUE",
            Func::Same => '(' . $this->nullSafeEquals($a, $b) . ')',
            Func::Ilike => "($a ILIKE $b)",
            Func::Collate => $this->collated($a, $option),
            // the option is 'i' or 'c' (case), for a replacement followed by the replacement in our $1 syntax
            Func::RegexMatch => '(' . $a . ($option === 'i' ? ' ~* ' : ' ~ ') . $b . ')',
            Func::RegexReplace => "REGEXP_REPLACE($a, $b, " . $this->spelling->literal(self::replacement(substr((string) $option, 1))) . ", '" . (str_starts_with((string) $option, 'i') ? 'gi' : 'g') . "')",
            // a figure from its WKB, x before y (docs/geometry.md)
            Func::PointValue => "CAST(point(CAST($a AS double precision), CAST($b AS double precision)) AS text)",
            // x y,x y,… as ((x,y),(x,y),…)
            Func::PlaneValue => PostgresFigures::planeValue($a, (string) $option),
            Func::PlaneToGeometry => PostgresFigures::figure(PostgresFigures::own($a, (string) $option), SqlType::from((string) $option)),
            Func::PathIsClosed => 'isclosed(' . PostgresFigures::own($a, 'path') . ')',
            Func::PointToGeometry => 'CAST(' . PostgresFigures::own($a, 'point') . ' AS geometry)',
            // point has no SRID, no height, no POINT EMPTY (PostGIS would drop them silently): refused, as MySQL's POINT SRID 0
            // does; what is no point PostGIS refuses
            Func::GeometryToPoint => "CAST(CASE WHEN ST_SRID($a) <> 0 OR ST_IsEmpty($a) OR ST_CoordDim($a) <> 2 THEN CAST(CAST('not a point of a plane: ' || ST_AsEWKT($a) AS integer) AS text)"
                . " ELSE CAST(CAST($a AS point) AS text) END AS text)",
            Func::GeometryValue => "ST_GeomFromWKB(decode($a, 'hex'), CAST($b AS integer))",
            // SUBSTRING … FROM gives the first group: the whole pattern is made that group
            Func::RegexSubstr => "SUBSTRING($a FROM " . ($option === 'i' ? "'(?i)(' || " : "'(' || ") . "$b || ')')",
            Func::Cast => $this->cast($a, $types[0] ?? null, (string) $option),
            Func::Format => PostgresZones::format($a, (string) $option),
            Func::CurrentDate => 'CURRENT_DATE',
            Func::CurrentTime => 'LOCALTIME', // CURRENT_TIME of PostgreSQL has an offset
            Func::CurrentUser => 'CAST(CURRENT_USER AS text)', // its own type, name, cuts texts next to it at 63 bytes
            Func::AddTime => PostgresDates::addTime($a, $b, (string) $option),
            Func::TimeDiff => "CAST(EXTRACT(EPOCH FROM ($a - $b)) * 1000000 AS bigint)",
            Func::MakeDate, Func::MakeTimestamp, Func::ToTimestamp, Func::LastDay, Func::DateBin, Func::LocalTimestamp => PostgresDates::made($fn, $option, $args),
            Func::ParseDate => PostgresZones::read($a, (string) $option, $this->spelling->literal(...)),
            Func::Position => "POSITION($a IN $b)",
            // SUBSTRING(text, ?, ?) with untyped parameters is the regular-expression form: FROM … FOR … is not
            Func::Substring => "SUBSTRING($a FROM CAST($b AS integer)" . (isset($args[2]) ? ' FOR CAST(' . $args[2] . ' AS integer)' : '') . ')',
            Func::DateTrunc => "DATE_TRUNC('" . $option . "', $a)",
            Func::AddInterval => $option === 'interval' ? PostgresDates::addMixed($a, $b) : PostgresDates::addInterval($a, $b, (string) $option),
            Func::IntervalOf => $option === 'months' ? "(CAST($a AS numeric) * " . PostgresDates::SHIFT . ')' : "CAST($a AS numeric)",
            Func::IntervalMonths => PostgresDates::intervalMonths($a),
            Func::IntervalTime => PostgresDates::intervalTime($a),
            Func::IntervalCompare => IntervalOrder::compare((string) $option, $a, $b, 'numeric', PostgresDates::monthDays(...)),
            Func::Is => "($a IS $option)",
            Func::Overlaps => "(($args[0], $args[1]) OVERLAPS ($args[2], $args[3]))",
            Func::Whole => "CASE WHEN CAST($a AS numeric) = TRUNC(CAST($a AS numeric)) THEN CAST($a AS bigint) ELSE CAST('not a whole number of months: ' || CAST($a AS text) AS bigint) END",
            Func::Diff => match ($option) {
                'month', 'quarter', 'year' => WholeMonths::diff(PostgresDates::months($b, $a), (string) $option, '/'),
                'microsecond' => "CAST(EXTRACT(EPOCH FROM ($a - $b)) * 1000000 AS bigint)",
                'interval' => IntervalOrder::period($b, $a, PostgresDates::months(...), static fn (string $later, string $earlier, string $months): string
                    => "CAST(EXTRACT(EPOCH FROM ($later - ($earlier + $months * INTERVAL '1 month'))) * 1000000 AS bigint)", 'numeric'),
                default => "CAST(TRUNC(EXTRACT(EPOCH FROM ($a - $b)) / " . ['second' => 1, 'minute' => 60, 'hour' => 3600, 'day' => 86400, 'week' => 604800][$option ?? 'second'] . ') AS bigint)',
            },
            Func::DayOfWeek => "CAST(EXTRACT(ISODOW FROM $a) AS integer)",
            // in hex, as MySQL gives it
            Func::Sha2 => sprintf("ENCODE(SHA%d(%s), 'hex')", (int) $option, self::bytesOf((string) $option, $args[0])),
            Func::Repeat, Func::SplitPart, Func::SplitToArray, Func::JoinArray, Func::ConcatWs, Func::Overlay, Func::Translate, Func::Initcap, Func::Encode, Func::Decode, Func::OctetLength, Func::Ascii, Func::Chr => PostgresStrings::call($fn, $option, $args, self::bytesOf(...)),
            Func::Sha1 => throw new PlacementException(PlacementError::FeatureNotSupported, 'SHA1(): PostgreSQL has it in an extension only, pgcrypto. SHA2(x, 256) is in both.'),
            Func::Sign => "CAST(SIGN($args[0]) AS integer)",
            default => strtoupper($fn->value) . '(' . implode(', ', $args) . ')',
        };
    }

    protected function stringAgg(string $value, string $separator, array $order, ?string $filter): string
    {
        $distinct = str_starts_with($value, 'DISTINCT ') ? 'DISTINCT ' : '';
        $plain = substr($value, strlen($distinct));

        // each once, in an order: STRING_AGG would have it only of the texts, 10 before 9 — an array has it of the values
        if ($distinct !== '' && $order !== []) {
            return 'ARRAY_TO_STRING(' . self::filtered(
                'ARRAY_AGG(DISTINCT ' . $plain . ' ORDER BY ' . implode(', ', $order) . ')',
                $plain . ' IS NOT NULL' . ($filter === null ? '' : ' AND (' . $filter . ')'),
            ) . ', ' . $separator . ')';
        }

        return self::filtered('STRING_AGG(' . $distinct . 'CAST(' . $plain . ' AS text), ' . $separator . ($order === [] ? '' : ' ORDER BY ' . implode(', ', $order)) . ')', $filter);
    }

    protected function arrayAgg(string $value, array $order, \EugeneErg\Preparer\Expression\ArrayOf $of, ?string $filter): string
    {
        $distinct = str_starts_with($value, 'DISTINCT ');
        $value = $distinct ? substr($value, 9) : $value;

        $orderBy = $order === [] ? '' : ' ORDER BY ' . implode(', ', $order);

        // arrays gathered: an array of arrays, jsonb
        if ($of->nested()) {
            return self::filtered('jsonb_agg(' . ($distinct ? 'DISTINCT ' : '') . PostgresArrays::toJson($value, $of->inner()) . $orderBy . ')', $filter);
        }

        return self::filtered('ARRAY_AGG(' . ($distinct ? 'DISTINCT ' : '') . 'CAST(' . $value . ' AS ' . PostgresArrays::element($of->elementType(), $of->element) . ')' . $orderBy . ')', $filter);
    }

    protected function boolAggregate(bool $and): string
    {
        return $and ? 'BOOL_AND' : 'BOOL_OR';
    }

    protected function percentile(\EugeneErg\Preparer\Expression\Aggregate\Percentile $of, string $value, array $order, ?string $filter): string
    {
        return $this->within(($of->continuous ? 'PERCENTILE_CONT(' : 'PERCENTILE_DISC(') . var_export($of->fraction, true) . ')', $of->order, !$of->continuous, $value, $order, $filter);
    }

    protected function mode(\EugeneErg\Preparer\Expression\Aggregate\Mode $of, string $value, array $order, ?string $filter): string
    {
        return $this->within('MODE()', $of->order, true, $value, $order, $filter);
    }

    protected function anyValue(string $value, SqlType $type, ?string $filter): string
    {
        return match (true) {
            $this->spelling->atLeast('16') => self::filtered("ANY_VALUE($value)", $filter),
            $type === SqlType::Array => self::filtered("MIN($value)", $filter), // an array of arrays is one array
            default => "(ARRAY_AGG($value) FILTER (WHERE $value IS NOT NULL" . ($filter === null ? '' : " AND ($filter)") . '))[1]',
        };
    }

    /** A row (a, b) with a NULL in it is counted by PostgreSQL. */
    protected function countDistinct(array $values, ?string $filter): string
    {
        return 'COUNT(DISTINCT (' . implode(', ', $values) . ')) FILTER (WHERE ' . implode(' AND ', [
            ...array_map(static fn (string $v): string => "($v) IS NOT NULL", $values),
            ...($filter === null ? [] : ["($filter)"]),
        ]) . ')';
    }

    protected function covariance(\EugeneErg\Preparer\Expression\Aggregate\Covariance $of, string $value, string $other, ?string $filter): string
    {
        return self::filtered("$of->function($value, $other)", $filter);
    }

    /** @param list<string> $order */
    private function within(string $function, \EugeneErg\Preparer\Query\Order $by, bool $taken, string $value, array $order, ?string $filter): string
    {
        $column = $by->value instanceof Field ? $by->value->columnType() : null;
        $enum = $taken && $column?->kind === TypeKind::Enum;
        // the value itself, not what stands for it in an ORDER BY: it is what is given back; of an enum its place in the list
        $sql = self::filtered("$function WITHIN GROUP (ORDER BY " . ($enum ? implode(', ', $order) : $value . ($by->descending ? ' DESC' : '')) . ')', $filter);

        return $enum ? '(' . PostgresColumns::textArray($column->values) . ')[' . $sql . ']' : $sql;
    }

    /** The database's own from version 14, one order of a tree; otherwise by hand. */
    protected function tree(Plain\With $entry): string
    {
        $order = array_values($entry->orders)[0] ?? null;
        $own = $this->spelling->atLeast('14') && count($entry->orders) < 2;

        foreach ($order->by ?? [] as $column) {
            $value = $entry->body?->list[$column] ?? throw new LogicException('A tree without a column.');
            $own = $own && $this->sorted($value) === $this->value($value); // it sorts by the bare columns
        }

        if (!$own) {
            return $this->treeByHand($entry);
        }

        $names = [...$entry->columns, ...array_keys($entry->orders), ...$entry->looped === null ? [] : [$entry->looped]];
        $path = 'path';

        while (in_array($path, $names, true)) {
            $path .= '_';
        }

        return $this->spelling->quote($entry->name) . ' (' . $this->names($entry->columns) . ') AS ('
            . $this->select($entry->body ?? throw new LogicException('An empty entry of WITH.'), inside: true)
            . ($entry->distinct ? ' UNION ' : ' UNION ALL ')
            . $this->select($entry->step ?? throw new LogicException('A recursive entry without a step.')) . ')'
            . ($order === null ? '' : ' SEARCH ' . ($order->depthFirst ? 'DEPTH' : 'BREADTH') . ' FIRST BY ' . $this->names($order->by) . ' SET ' . $this->names(array_keys($entry->orders)))
            . ($entry->looped === null ? '' : ' CYCLE ' . $this->names($entry->cycle) . ' SET ' . $this->spelling->quote($entry->looped) . ' USING ' . $this->spelling->quote($path));
    }

    protected function treeRow(array $values): string
    {
        return PostgresTree::row(array_map(fn (Plain\Value $v): string => $this->value($v), $values));
    }

    protected function treePath(string $row, ?string $before): string
    {
        return PostgresTree::path($row, $before);
    }

    protected function treePassed(string $row, string $path): string
    {
        return PostgresTree::passed($row, $path);
    }

    protected function treeKey(array $values, ?string $level, ?string $before): string
    {
        $keys = array_map(fn (Plain\Value $v): string => $this->sorted($v), $values);

        return $level === null ? PostgresTree::path(PostgresTree::row($keys), $before) : PostgresTree::level($level, $keys);
    }

    protected function longConcatHint(): string
    {
        return '';
    }

    protected function merge(Plain\Merge $merge, Plain\Statement $statement): string
    {
        if (!$this->spelling->atLeast('15')) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'MERGE is of PostgreSQL from version 15.');
        }

        if ($merge->returning !== [] && !$this->spelling->atLeast('17')) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'What MERGE has changed: PostgreSQL returns it from version 17.');
        }

        return parent::merge($merge, $statement);
    }

    protected function mergeCase(MergeCase $case): string
    {
        return $case === MergeCase::NotMatchedBySource && !$this->spelling->atLeast('17')
            ? throw new PlacementException(PlacementError::FeatureNotSupported, 'WHEN NOT MATCHED BY SOURCE is of PostgreSQL from version 17: before it, DELETE or UPDATE … WHERE NOT EXISTS beside the MERGE, in one transaction.')
            : parent::mergeCase($case);
    }

    protected function adapted(Plain\Select $select): Plain\Select
    {
        $select = $this->spelling->atLeast('19') ? $select : parent::adapted($select); // IGNORE NULLS of its own

        return (new InnerKeys(fn (): string => $this->alias()))->split($select, self::hasConstant(...), self::hasConstant(...));
    }

    /** A distance with a fraction is not of whole numbers there: they are measured as decimals. */
    protected function windowOrder(Plain\Windowed $v): array
    {
        $frame = $v->function->window->frame;
        $only = $v->order[0] ?? null;

        return $only !== null && in_array($only->value->of->sqlType(), [SqlType::Integer, SqlType::Unknown], true) && $frame?->kind === Frame::RANGE && (is_float($frame->start) || is_float($frame->end))
            ? [$this->orderItem($this->key($only)->readAs('CAST(' . $this->value($only->value) . ' AS numeric)'))]
            : parent::windowOrder($v);
    }

    protected function series(Plain\Series $series, string $from, string $to, string $alias, string $name): string
    {
        // a parameter says no type, and there are several such functions
        $whole = static fn (string $sql, Plain\Value $v): string => $v->of->sqlType() === SqlType::Integer && !$v instanceof Plain\Constant ? $sql : "CAST($sql AS bigint)";

        return $series->of->step instanceof Span
            ? PostgresSeries::of($from, $to, $series->of->step, $series->ofDays(), $alias, $name, $this->span(...))
            : PostgresSeries::of($whole($from, $series->from), $whole($to, $series->to), $series->of->step, false, $alias, $name, $this->span(...));
    }

    /** Hours, not days: a day is 24 hours here, and in a time zone theirs may be 23. */
    protected function span(Span $span): string
    {
        [$amount, $unit] = $span->time();
        [$amount, $unit] = $unit === 'DAY' ? [$amount * 24, 'HOUR'] : [$amount, $unit];
        $parts = [...($span->months === 0 ? [] : [abs($span->months) . ' months']), ...($amount === 0 ? [] : [$amount . ' ' . strtolower($unit) . 's'])];

        return "INTERVAL '" . implode(' ', $parts) . "'";
    }

    protected function orderItem(SortKey $key): string
    {
        // PostgreSQL's own: NULL greater than any value; NULLS … only where that is not what is asked
        $own = $key->descending ? Nulls::First : Nulls::Last;

        return $key . ($key->descending ? ' DESC' : '') . ($key->nulls === $own || !$key->nullable ? '' : ' NULLS ' . strtoupper($key->nulls->value));
    }

    protected function rangeSort(string $range, \EugeneErg\Preparer\Expression\RangeOf $of): string
    {
        return $range;
    }

    protected function enumPositions(string $array, array $values): string
    {
        return '(SELECT CASE WHEN q.a IS NOT NULL THEN ARRAY(SELECT CAST(array_position(' . PostgresColumns::textArray($values) . ', u.e) AS bigint)'
            . " FROM unnest(q.a) WITH ORDINALITY AS u(e, n) ORDER BY u.n) END FROM (SELECT CAST($array AS text[]) AS a) AS q)";
    }

    protected function setSort(string $set): string
    {
        // the sign bit turned over: a bigint sorts as an unsigned number
        return "($set # CAST(-9223372036854775808 AS bigint))";
    }

    protected function inetSort(string $inet): string
    {
        return $inet;
    }

    protected function rangeAgg(string $value, \EugeneErg\Preparer\Expression\RangeOf $of, ?string $filter): string
    {
        return self::filtered('range_agg(' . $value . ')', $filter);
    }

    protected function unnestRanges(string $multirange, string $alias, string $value, string $ordinality): string
    {
        return "unnest($multirange) WITH ORDINALITY AS $alias($value, $ordinality)";
    }

    /** CAST(x AS type) (docs/functions.md, Conversions); $option — as Expression\Cast writes it. */
    private function cast(string $a, ?SqlType $from, string $option): string
    {
        [$name, $detail] = [...explode(':', $option), ''];
        $to = SqlType::from($name);

        if ($from === SqlType::DateTime && $to === SqlType::String) {
            $a = "TO_CHAR($a, 'YYYY-MM-DD HH24:MI:SS')"; // Y-m-d H:i:s whatever fractions the column keeps

            return $detail === '' ? $a : "CAST($a AS varchar($detail))";
        }

        if ($from === SqlType::Time && $to === SqlType::String) {
            $a = "TO_CHAR($a, 'HH24:MI:SS')";

            return $detail === '' ? $a : "CAST($a AS varchar($detail))";
        }

        // PostgreSQL casts only integers to boolean
        if ($to === SqlType::Boolean && in_array($from, [SqlType::Integer, SqlType::Numeric, SqlType::Float], true)) {
            return "($a <> 0)";
        }

        // whatever the column is, its text tells: 5, 0.5, true, 'yes'
        if ($to === SqlType::Boolean && $from === SqlType::Unknown) {
            $word = "LOWER(BTRIM(CAST($a AS text)))";

            return "CASE WHEN $word IN (" . Texts::TRUE_WORDS . ") THEN TRUE WHEN $word IN (" . Texts::FALSE_WORDS . ") THEN FALSE"
                . " WHEN $word ~ '" . Texts::JSON_NUMBER . "' THEN CAST($word AS numeric) <> 0 ELSE CAST($word AS boolean) END";
        }

        $type = match (true) {
            $detail === '' => $this->castType($to),
            $to === SqlType::Integer => ['2' => 'smallint', '8' => 'bigint'][rtrim($detail, '!')] ?? 'integer',
            $to === SqlType::Numeric => "numeric($detail)",
            $to === SqlType::Float => 'real',
            $to === SqlType::String => "varchar($detail)",
            $detail === 'date' => 'date',
            $to === SqlType::Time => "time($detail)",
            default => "timestamp($detail)",
        };

        // a text with an offset would lose it silently, 'Jan 2' and 'now' are PostgreSQL's own
        if ($from === SqlType::String && $to === SqlType::DateTime) {
            return "CASE WHEN CAST($a AS text) ~ '" . Texts::DATE_TEXT . "' THEN CAST(CAST($a AS text) AS $type) ELSE CAST('not a date: ' || CAST($a AS text) AS $type) END";
        }

        // 'now' and '10:00 PM' are PostgreSQL's own
        if ($from === SqlType::String && $to === SqlType::Time) {
            return "CASE WHEN CAST($a AS text) ~ '" . Texts::TIME_TEXT . "' THEN CAST(CAST($a AS text) AS $type) ELSE CAST('not a time of day: ' || CAST($a AS text) AS $type) END";
        }

        return "CAST($a AS $type)";
    }

    protected function bytes(Literal|Param $value): string
    {
        return 'CAST(' . ($value instanceof Param
            ? $this->param($value->asHex())
            : $this->param(is_string($value->value) ? PostgresSpelling::hex($value->value) : $value->value, $value->secret)) . ' AS bytea)';
    }

    protected function moment(string $sql): string
    {
        return "CAST($sql AS timestamptz)";
    }

    protected function rowOrder(\EugeneErg\Preparer\Expression\Function\RowOrder $order, bool $volatile): \EugeneErg\Preparer\Expression\Expression
    {
        return $order; // an index on (a, b) reads it
    }

    protected function fraction(string $sql, int|float|string|null $value, bool $known): string
    {
        return $known ? $sql : $this->constant($sql, SqlType::Numeric, $value);
    }

    protected function aggregate(string $function, ?string $value, bool $distinct, ?string $filter): string
    {
        return self::filtered($function . '(' . ($value === null ? '*' : ($distinct ? 'DISTINCT ' : '') . $value) . ')', $filter);
    }

    private static function filtered(string $aggregate, ?string $filter): string
    {
        return $filter === null ? $aggregate : $aggregate . ' FILTER (WHERE ' . $filter . ')';
    }

    protected function constant(string $sql, SqlType $type, int|float|string|null $value): string
    {
        // bigint: 3000000000 is a constant too
        return 'CAST(' . $sql . ' AS ' . ($type === SqlType::Integer ? 'bigint' : 'numeric') . ')';
    }

    /** A parameter without a type is a text, and SUM(CASE WHEN … THEN 1 ELSE 0 END) would add texts. */
    protected function constantOf(string $sql, SqlType $type, array $beside): string
    {
        $any = static fn (Closure $is): bool => array_filter($beside, $is) !== [];

        return match (true) {
            $this->inline, in_array($type, [SqlType::Unknown, SqlType::Json, SqlType::Array], true) => $sql,
            $type === SqlType::DateTime && $any(static fn (Expression $e): bool => $e instanceof Literal && $e->moment) => "CAST($sql AS timestamptz)",
            // functions take integer where bigint is none of theirs: LEFT(name, CASE … END)
            $type === SqlType::Integer && $any(static fn (Expression $e): bool => !$e instanceof Literal || is_int($e->value) && abs($e->value) > 2147483647) => "CAST($sql AS bigint)",
            default => "CAST($sql AS " . $this->castType($type) . ')',
        };
    }

    protected function json(bool $object, array $parts): string
    {
        // a function takes 100 arguments at most
        return $this->jsonJoined(array_map(
            static fn (array $some): string => ($object ? 'jsonb_build_object(' : 'jsonb_build_array(') . implode(', ', $some) . ')',
            $parts === [] ? [[]] : array_chunk($parts, 100),
        ));
    }

    protected function sampled(string $table, string $alias, Sample $sample): string
    {
        $number = fn (int|float|Param $n): string => $n instanceof Param ? 'CAST(' . $this->param($n) . ' AS double precision)' : json_encode($n, JSON_THROW_ON_ERROR);

        return "$table AS $alias TABLESAMPLE " . ($sample->pages ? 'SYSTEM' : 'BERNOULLI') . ' (' . $number($sample->percent) . ')'
            . ($sample->seed === null ? '' : ' REPEATABLE (' . $number($sample->seed) . ')');
    }

    /** Those in WITH and the statement itself see the tables as they were before all of it. */
    protected function several(Plain\Several $several, Plain\Statement $statement): string
    {
        $changes = $counts = [];

        foreach ($several->changes as $i => $change) {
            $name = $this->spelling->quote('__c' . $i);
            $changes[] = $name . ' AS (' . $this->modify($change) . ' RETURNING 1)';
            $counts[] = "(SELECT COUNT(*) FROM $name)";
        }

        $with = $this->with($statement);

        return ($with === '' ? 'WITH ' : rtrim($with) . ', ') . implode(', ', $changes) . ' SELECT ' . implode(' + ', $counts) . ' AS ' . $this->spelling->quote('changed');
    }

    protected function counted(): string
    {
        return 'changed';
    }

    protected function jsonSet(string $json, array $tree): string
    {
        return PostgresJson::set($json, $tree);
    }

    protected function once(string $columns): string
    {
        return "SELECT $columns OFFSET 0"; // else each reading of it would be computed anew
    }

    protected function jsonJoined(array $parts): string
    {
        return count($parts) === 1 ? $parts[0] : '(' . implode(' || ', $parts) . ')';
    }

    protected function inJson(string $sql, SqlType $type, ?ColumnType $column): string
    {
        return $sql;
    }

    protected function jsonArrayAgg(string $value, array $order, array $types, bool $nulls, ?string $filter): string
    {
        $aggregate = 'jsonb_agg(' . $value . $this->orderBy($order) . ')';

        return $nulls ? self::filtered($aggregate, $filter) : 'COALESCE('
            . self::filtered($aggregate, $filter === null ? "$value IS NOT NULL" : "($filter) AND $value IS NOT NULL")
            . ', CASE WHEN ' . self::filtered('COUNT(*)', $filter) . " > 0 THEN CAST('[]' AS jsonb) END)";
    }

    protected function jsonObjectAgg(string $key, string $value, ?string $filter): string
    {
        return self::filtered("jsonb_object_agg($key, $value)", $filter);
    }

    protected function rowCell(string $sql, SqlType $type): string
    {
        // any whole number PHP has, not only what 4 bytes hold
        return $type === SqlType::Integer ? 'CAST(' . $sql . ' AS bigint)' : parent::rowCell($sql, $type);
    }

    /** A function is found by the types of its arguments, and forgets the size of numeric(12, 2): both said here. */
    protected function givenAs(ColumnType $type, Plain\Value $value): string
    {
        $sql = parent::givenAs($type, $value);

        return match (true) {
            $value instanceof Plain\Column && $value->kept === $type => $sql,
            // CAST to varchar(20) would cut the text off
            $type->kind === TypeKind::String && $type->raw === null => $value instanceof Plain\Constant ? "CAST($sql AS text)" : $sql,
            default => "CAST($sql AS " . PostgresColumns::columnType($type) . ')',
        };
    }

    /** A parameter of no type is a text in the end. */
    protected function constantCell(string $sql, SqlType $type): string
    {
        return $this->rowCell($sql, $type);
    }

    protected function typedValue(string $sql, SqlType $type): string
    {
        return match ($type) {
            SqlType::DateTime => "CAST($sql AS timestamp)",
            SqlType::Time => str_starts_with($sql, 'CAST(') ? $sql : "CAST($sql AS time)",
            default => $sql,
        };
    }

    /** $1 / $0 / \$ / \\ (ICU, as in MySQL) into PostgreSQL's \1 / \& / $ / \\. */
    private static function replacement(string $text): string
    {
        $out = '';

        for ($i = 0, $n = strlen($text); $i < $n; $i++) {
            $c = $text[$i];
            $next = $text[$i + 1] ?? '';

            if ($c === '\\' && $next !== '') {
                $out .= $next === '\\' ? '\\\\' : $next;
                $i++;
            } elseif ($c === '$' && ctype_digit($next)) {
                $out .= $next === '0' ? '\\&' : '\\' . $next;
                $i++;
            } else {
                $out .= $c === '\\' ? '\\\\' : $c;
            }
        }

        return $out;
    }

    protected function assemble(SelectParts $parts): string
    {
        return match (true) {
            $parts->ties && !$this->spelling->atLeast('13') => $this->tied($parts),
            $parts->distinctOn !== [] => $this->selected($parts, 'DISTINCT ON (' . implode(', ', $parts->distinctOn) . ') '),
            default => parent::assemble($parts),
        };
    }

    /**
     * No LIMIT here: the rows are found first, by a key, or by their place where none is known, and locked — so that
     * another such change at the same time takes the next ones, not the same. In WITH they are found once: IN (SELECT …
     * LIMIT) could be read again for each row, and take more.
     */
    protected function firstRows(Table $table, string $from, string $where, array $order, int|Param $limit): string
    {
        // ctid is the place in one table: of a partitioned one the partition is said too
        $key = implode(', ', $this->rowKey($table) ?? ['tableoid', 'ctid']);

        return ' WHERE (' . $key . ') IN (WITH r AS' . $this->withMaterialized(true) . ' (SELECT ' . $key . ' FROM ' . $from . ($where === '' ? '' : ' WHERE ' . $where)
            . $this->orderBy($order) . $this->limitOffset($limit, 0) . ' FOR UPDATE) SELECT ' . $key . ' FROM r)';
    }

    /** OLD of RETURNING is from version 18. */
    protected function oldSaid(): ?\Closure
    {
        return $this->spelling->atLeast('18') ? fn (string $column): string => 'old.' . $this->spelling->quote($column) : null;
    }

    protected function noOld(Old $old): \Throwable
    {
        return new PlacementException(PlacementError::FeatureNotSupported, sprintf('What "%s" of "%s" was before an upsert or a MERGE: PostgreSQL says it from version 18.', $old->column, $old->table->getName()));
    }

    /**
     * Before version 18 the rows are found and locked first, with what they are, and the update takes them by a key. By
     * their places, ctid, it would pass over a row that another has changed meanwhile.
     */
    protected function modify(Plain\Modify $modify): string
    {
        $columns = array_values(array_unique(array_map(static fn (Old $o): string => $o->column, array_merge([], ...array_map(Plain\Reading::old(...), array_values($modify->returning))))));

        if ($columns === [] || $this->oldSaid() !== null) {
            return parent::modify($modify);
        }

        $key = $this->rowKey($modify->target) ?? throw new PlacementException(PlacementError::FeatureNotSupported, sprintf(
            'What rows of "%s" were before the change: PostgreSQL says it from version 18, and before it they are found by a key. Describe the table with its primary key.',
            $modify->target->getName(),
        ));
        $of = $this->place($modify->place);
        $was = $this->spelling->quote($this->alias());
        $names = [];

        foreach ($columns as $i => $column) {
            $names[$column] = $this->spelling->quote('o' . ($i + 1));
        }

        $list = [
            ...array_map(fn (string $k, int $i): string => "$of.$k AS " . $this->spelling->quote('k' . ($i + 1)), $key, array_keys($key)),
            ...array_map(fn (string $column, string $name): string => "$of." . $this->spelling->quote($column) . " AS $name", array_keys($names), $names),
        ];
        $where = $this->allOf($modify->where);

        return $this->updateSet($modify)
            . ' FROM (WITH r AS' . $this->withMaterialized(true) . ' (SELECT ' . implode(', ', $list) . ' FROM ' . $this->table($modify->target) . " AS $of"
            . ($where === '' ? '' : ' WHERE ' . $where) . $this->orderBy(array_map(fn (Plain\Order $o): SortKey => $this->key($o), $modify->orderBy))
            . ($modify->limit === null ? '' : $this->limitOffset($modify->limit, 0)) . " FOR UPDATE) SELECT * FROM r) AS $was"
            . ' WHERE ' . implode(' AND ', array_map(fn (string $k, int $i): string => "$of.$k = $was." . $this->spelling->quote('k' . ($i + 1)), $key, array_keys($key)))
            . $this->returnedRows($modify->returning, static fn (string $column): string => $was . '.' . $names[$column]);
    }

    protected function excludedRow(bool $values): string
    {
        return 'EXCLUDED.%s';
    }

    protected function onConflict(Plain\Insert $insert, Plain\Conflict $conflict, ?array $set, ?string $where): string
    {
        $key = array_map(fn (string|Plain\Value $k): string => is_string($k) ? $this->spelling->quote($k) : '(' . $this->ofIndex($k) . ')', $conflict->key);
        $on = ' ON CONFLICT' . ($key === [] ? '' : ' (' . implode(', ', $key) . ')') . ($conflict->among === null ? '' : ' WHERE ' . $this->ofIndex($conflict->among));

        return $set === null ? $on . ' DO NOTHING' : $on . ' DO UPDATE SET '
            . implode(', ', array_map(static fn (string $column, string $value): string => $column . ' = ' . $value, array_keys($set), $set))
            . ($where === null ? '' : ' WHERE ' . $where);
    }

    protected function readColumn(ColumnType $type, string $sql): string
    {
        return PostgresColumns::readColumn($type, $sql);
    }

    protected function jsonMember(string $json, ColumnType $type): string
    {
        return PostgresArrays::member($json, $type);
    }

    protected function writeColumn(ColumnType $type, string $sql): string
    {
        return PostgresColumns::writeColumn($type, $sql);
    }
}
