<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\Preparer\Enum\Encoding;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\Coalesce;
use EugeneErg\Preparer\Expression\Function\Concat;
use EugeneErg\Preparer\Expression\Function\Length;
use EugeneErg\Preparer\Expression\Function\Lower;
use EugeneErg\Preparer\Expression\Function\Now;
use EugeneErg\Preparer\Expression\Function\NewUuid;
use EugeneErg\Preparer\Expression\Function\Random;
use EugeneErg\Preparer\Expression\Function\Upper;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Number;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\DateTimeType;
use EugeneErg\Preparer\Type\DurationType;
use EugeneErg\Preparer\Type\GeometryType;
use EugeneErg\Preparer\Type\InetType;
use EugeneErg\Preparer\Type\JsonType;
use EugeneErg\Preparer\Type\MultiRangeType;
use EugeneErg\Preparer\Type\NumericType;
use EugeneErg\Preparer\Type\RangeType;
use EugeneErg\Preparer\Type\StringType;

/**
 * Functions by their names, ranges and figures among them.
 *
 * @internal
 */
final class FunctionBuilder
{
    public function __construct(private readonly Builder $builder, private readonly Tree $tree)
    {
    }

    public function function(Node $node, Scope $scope): Expression
    {
        $token = $this->tree->token($node, 'function');
        $name = strtolower($token->value);
        $standard = [
            'ceiling' => 'CEIL(x)', 'pow' => 'POWER(x, y)', 'substr' => 'SUBSTRING(x FROM a FOR b)', 'substring' => 'SUBSTRING(x FROM a FOR b)',
            'length' => 'CHAR_LENGTH(x)', 'ltrim' => 'TRIM(LEADING FROM x)', 'rtrim' => 'TRIM(TRAILING FROM x)', 'now' => 'CURRENT_TIMESTAMP',
            'localtime' => 'CURRENT_TIME', 'rand' => 'random()', 'datediff' => "date_diff('day', from, to)", 'regexp_like' => "x LIKE_REGEX 'pattern' [FLAG 'i']",
            'regexp_substr' => "SUBSTRING_REGEX('pattern' IN x)", 'regexp_replace' => "TRANSLATE_REGEX('pattern' IN x WITH 'replacement')",
            'json_typeof' => 'jsonb_typeof(x)',
            'truncate' => 'TRUNC(x, 2)', 'log10' => 'LOG(10, x)', 'log2' => 'LOG(2, x)', 'cbrt' => 'ROOT(x, 3)',
        ][$name] ?? null;

        // PostgreSQL's array functions: other meanings (array_length of {} is NULL) or other spellings
        $arrays = ['array_length' => 'CARDINALITY(a)', 'array_upper' => 'CARDINALITY(a)', 'array_lower' => 'a[1] (arrays count from 1)',
            'array_ndims' => 'an array of arrays (docs/arrays.md)', 'array_append' => 'a || ARRAY[x]', 'array_prepend' => 'ARRAY[x] || a',
            'array_cat' => 'a || b', 'array_position' => 'x = ANY (a)'][$name] ?? null;

        $other = [
            'sha' => 'SHA1(x)', 'sha224' => 'SHA2(x, 224)', 'sha256' => 'SHA2(x, 256)', 'sha384' => 'SHA2(x, 384)', 'sha512' => 'SHA2(x, 512)',
            'uuid' => 'GEN_RANDOM_UUID() or UUIDV7()',
            'ord' => 'ASCII(x)',
            'jsonb_array_length' => 'JSON_ARRAY_LENGTH(json)', 'json_length' => 'JSON_ARRAY_LENGTH(json)', 'jsonb_object_keys' => 'JSON_KEYS(json)', 'json_object_keys' => 'JSON_KEYS(json)',
            'jsonb_strip_nulls' => 'JSON_STRIP_NULLS(json)', 'json_set' => 'SET data.to.zip = x in an UPDATE', 'jsonb_set' => 'SET data.to.zip = x in an UPDATE',
            'json_merge_patch' => 'a || b', 'json_serialize' => 'CAST(json AS text)', 'json_scalar' => "CAST('5' AS jsonb)",
            'to_date' => "CAST(x AS date FORMAT 'DD.MM.YYYY')", 'str_to_date' => "CAST(x AS timestamp FORMAT 'DD.MM.YYYY HH24:MI')",
            'from_unixtime' => 'TO_TIMESTAMP(n)', 'unix_timestamp' => 'EXTRACT(EPOCH FROM at)',
            'to_timestamp' => count($this->tree->nodes($node)) === 2 ? "CAST(x AS timestamp FORMAT 'DD.MM.YYYY HH24:MI')" : null,
            'hex' => "ENCODE(x, 'hex')", 'unhex' => "DECODE(x, 'hex')", 'to_base64' => "ENCODE(x, 'base64')", 'from_base64' => "DECODE(x, 'base64')",
            'substring_index' => "SPLIT_PART(x, ',', 1)", 'bit_length' => 'OCTET_LENGTH(x) * 8',
        ][$name] ?? null;

        if ($other !== null) {
            throw $this->tree->error($node, "Write $other (one spelling per operation: docs/syntax.md, C5).");
        }

        if ($arrays !== null) {
            throw $this->tree->error($node, "Write $arrays (one spelling per operation: docs/syntax.md, C5).");
        }

        if ($standard !== null) {
            $this->tree->canonical($token, $standard);
        }

        if (in_array($name, ['current_date', 'current_time', 'current_timestamp', 'current_user', 'localtimestamp'], true) && str_contains($node->text, '(')) {
            $this->tree->canonical($token, strtoupper($name));
        }

        $name = ['localtime' => 'current_time', 'ceiling' => 'ceil', 'pow' => 'power', 'substr' => 'substring'][$name] ?? $name;
        $zoned = ['to_char' => "CAST(at AS text FORMAT 'DD.MM.YYYY')", 'date_format' => "CAST(at AS text FORMAT 'DD.MM.YYYY')", 'convert_tz' => "at AT TIME ZONE 'Europe/Berlin'"][$name] ?? null;

        if ($zoned !== null) {
            throw $this->tree->error($node, "Write $zoned (one spelling per operation: docs/syntax.md, C5).");
        }

        if ($name === 'log' && count($this->tree->nodes($node)) === 1) {
            throw $this->tree->error($node, 'LOG(x) is of 10 in PostgreSQL and of e in MySQL: write LOG(10, x) or LN(x).');
        }

        $arguments = $this->builder->comparisons->each($this->tree->nodes($node), $scope);
        $arity = [
            'coalesce' => [1, null], 'concat' => [1, null], 'greatest' => [1, null], 'least' => [1, null],
            'lower' => [1, 1], 'upper' => [1, 1], 'length' => [1, 1], 'char_length' => [1, 1], 'now' => [0, 0], 'current_timestamp' => [0, 0],
            'current_date' => [0, 0], 'current_time' => [0, 0], 'current_user' => [0, 0], 'localtimestamp' => [0, 0], 'make_date' => [3, 3], 'make_timestamp' => [6, 6], 'to_timestamp' => [1, 1], 'last_day' => [1, 1], 'date_bin' => [3, 3], 'random' => [0, 0], 'rand' => [0, 0], 'round' => [1, 2], 'abs' => [1, 1], 'floor' => [1, 2], 'ceil' => [1, 2], 'trunc' => [1, 2],
            'exp' => [1, 1], 'ln' => [1, 1], 'log' => [2, 2], 'root' => [2, 2], 'sin' => [1, 1], 'cos' => [1, 1], 'tan' => [1, 1], 'asin' => [1, 1], 'acos' => [1, 1], 'atan' => [1, 1],
            'atan2' => [2, 2], 'degrees' => [1, 1], 'radians' => [1, 1],
            'mod' => [2, 2], 'power' => [2, 2], 'sqrt' => [1, 1], 'sign' => [1, 1], 'substring' => [2, 3], 'trim' => [1, 1], 'ltrim' => [1, 1],
            'rtrim' => [1, 1], 'replace' => [3, 3], 'left' => [2, 2], 'right' => [2, 2], 'lpad' => [3, 3], 'rpad' => [3, 3], 'reverse' => [1, 1],
            'pi' => [0, 0], 'gcd' => [2, 2], 'lcm' => [2, 2], 'factorial' => [1, 1], 'width_bucket' => [4, 4], 'bit_count' => [1, 1], 'to_hex' => [1, 1], 'ascii' => [1, 1], 'chr' => [1, 1],
            'repeat' => [2, 2], 'split_part' => [3, 3], 'string_to_array' => [2, 2], 'array_to_string' => [2, 3], 'concat_ws' => [2, null], 'translate' => [3, 3],
            'initcap' => [1, 1], 'encode' => [2, 2], 'decode' => [2, 2], 'octet_length' => [1, 1],
            'md5' => [1, 1], 'sha1' => [1, 1], 'sha2' => [2, 2], 'gen_random_uuid' => [0, 0], 'uuidv7' => [0, 0],
            'nullif' => [2, 2], 'grouping' => [1, 1], 'date_trunc' => [2, 2], 'datediff' => [2, 2],
            'regexp_like' => [2, 3], 'regexp_substr' => [2, 3], 'regexp_replace' => [3, 4], 'jsonb_typeof' => [1, 1], 'json_array_length' => [1, 1], 'json_keys' => [1, 1], 'json_strip_nulls' => [1, 1], 'json_typeof' => [1, 1], 'date_diff' => [3, 3], 'date_interval' => [2, 2],
            'cardinality' => [1, 1], 'array_max_cardinality' => [1, 1], 'trim_array' => [2, 2],
            'int4range' => [2, 3], 'int8range' => [2, 3], 'numrange' => [2, 3], 'daterange' => [2, 3], 'tsrange' => [2, 3], 'tstzrange' => [2, 3],
            'int4multirange' => [0, null], 'int8multirange' => [0, null], 'nummultirange' => [0, null], 'datemultirange' => [0, null], 'tsmultirange' => [0, null],
            'tstzmultirange' => [0, null], 'multirange' => [1, 1], 'range_merge' => [1, 1], 'host' => [1, 1], 'masklen' => [1, 1], 'family' => [1, 1],
            'network' => [1, 1], 'broadcast' => [1, 1], 'netmask' => [1, 1], 'hostmask' => [1, 1], 'set_masklen' => [2, 2],
            'isempty' => [1, 1], 'lower_inc' => [1, 1], 'upper_inc' => [1, 1], 'lower_inf' => [1, 1], 'upper_inf' => [1, 1],
            'to_tsvector' => [1, null], 'websearch_to_tsquery' => [1, 2], 'ts_rank' => [2, 2], 'occurrences' => [2, 2],
            'st_geomfromtext' => [1, 2], 'st_distance' => [2, 2], 'st_distancesphere' => [2, 2], 'st_area' => [1, 1], 'st_length' => [1, 1],
            'st_contains' => [2, 2], 'st_within' => [2, 2], 'st_intersects' => [2, 2], 'st_dwithin' => [3, 3], 'st_x' => [1, 1], 'st_y' => [1, 1], 'st_srid' => [1, 1], 'st_z' => [1, 1], 'st_m' => [1, 1], 'st_3ddistance' => [2, 2], 'center' => [1, 1], 'radius' => [1, 1],
        ][$name];

        if (count($arguments) < $arity[0] || ($arity[1] !== null && count($arguments) > $arity[1])) {
            throw $this->tree->error($node, sprintf(
                '%s takes %s argument(s).',
                strtoupper($name),
                $arity[1] === null ? 'at least ' . $arity[0] : ($arity[0] === $arity[1] ? $arity[0] : $arity[0] . '–' . $arity[1]),
            ));
        }

        $first = $arguments[0] ?? new Literal(null);
        $call = static fn (Func $fn, SqlType $type, Expression ...$args): Call => new Call($fn, $type, null, ...$args);

        // ts_rank(to_tsvector(c, text), websearch_to_tsquery(c, '…')), PostgreSQL's; occurrences(text, '…'), ours (docs/search.md)
        if ($name === 'ts_rank') {
            [$vector, $query] = $arguments;

            if (!$vector instanceof \EugeneErg\Preparer\Expression\Function\TextVector || !$query instanceof \EugeneErg\Preparer\Expression\Function\TextQuery
                || $vector->language !== $query->search->language) {
                throw $this->tree->error($node, "ts_rank(to_tsvector('simple', text), websearch_to_tsquery('simple', '…')): one configuration on both (docs/search.md).");
            }

            return new \EugeneErg\Preparer\Expression\Function\TextScore($query->search, 'rank', ...$vector->arguments->toArray());
        }

        // of a circle, PostgreSQL's names (docs/geometry.md)
        if ($name === 'center' || $name === 'radius') {
            $circle = AbstractType::of($first);

            return $circle instanceof \EugeneErg\Preparer\Type\CircleType
                ? ($name === 'center' ? $circle->center() : $circle->radius())->expression
                : throw $this->tree->error($node, strtoupper($name) . ' takes a circle (docs/geometry.md).');
        }

        // figures, by the standard's names (docs/geometry.md); ST_DistanceSphere is PostGIS's
        if (str_starts_with($name, 'st_')) {
            if ($name === 'st_geomfromtext') {
                $srid = $arguments[1] ?? new Literal(0);

                return $first instanceof Literal && is_string($first->value) && $srid instanceof Literal && is_int($srid->value)
                    ? GeometryType::value(\EugeneErg\Preparer\Geometry::of($first->value, $srid->value))->expression
                    : throw $this->tree->error($node, "ST_GeomFromText('POINT(1 2)', 4326) takes its WKT and SRID as they are, known now (docs/geometry.md).");
            }

            $figure = fn (Expression $e): GeometryType => $e->sqlType()->isFigure()
                ? new GeometryType($e->sqlType()->isPlaneFigure() ? GeometryType::asFigure($e) : $e)
                : throw $this->tree->error($node, strtoupper($name) . ' takes figures: a column of them or ST_GeomFromText(…) (docs/geometry.md).'
                    . ($e->sqlType() === SqlType::Unknown ? ' The type of this one is not known: {$table->column(\'at\', Column::point())} says it.' : ''));
            // a circle and an endless line have functions of their own; so has a point next to them
            $own = static fn (?Expression $e): bool => $e !== null && in_array($e->sqlType(), [SqlType::Circle, SqlType::Line], true);

            if ($own($first) || $own($arguments[1] ?? null)) {
                return $this->round($node, $name, $arguments);
            }

            $a = $figure($first);

            return match ($name) {
                'st_z' => $a->z()->expression,
                'st_m' => $a->m()->expression,
                'st_3ddistance' => $a->distance3d($figure($arguments[1]))->expression,
                'st_distance' => $a->distance($figure($arguments[1]))->expression,
                'st_distancesphere' => $a->sphereDistance($figure($arguments[1]))->expression,
                'st_area' => $a->area()->expression,
                'st_length' => $a->length()->expression,
                'st_contains' => $a->contains($figure($arguments[1]))->expression,
                'st_within' => $a->within($figure($arguments[1]))->expression,
                'st_intersects' => $a->intersects($figure($arguments[1]))->expression,
                'st_dwithin' => in_array($arguments[2]->sqlType(), [SqlType::Integer, SqlType::Numeric, SqlType::Float], true)
                    ? $a->withinDistance($figure($arguments[1]), new NumericType($arguments[2]))->expression
                    : throw $this->tree->error($node, 'ST_DWithin(a, b, distance): the distance is a number (docs/geometry.md).'),
                'st_x' => $a->x()->expression,
                'st_y' => $a->y()->expression,
                default => $a->srid()->expression,
            };
        }

        if ($name === 'occurrences') {
            return $arguments[1] instanceof Literal && is_string($arguments[1]->value)
                ? new \EugeneErg\Preparer\Expression\Function\TextScore(\EugeneErg\Preparer\Expression\TextSearch::parse($arguments[1]->value), 'occurrences', $first)
                : throw $this->tree->error($node, "occurrences(text, '…') takes the search as text known now — '…', {Sql::value(\$s)} or :q given in the bindings (docs/search.md).");
        }

        // full-text search (docs/search.md): the configuration written out — without it PostgreSQL takes the
        // server's, usually with stemming, which is not ours to guess; 'simple' is words as they are
        if (in_array($name, ['to_tsvector', 'websearch_to_tsquery'], true)) {
            $config = count($arguments) >= 2 ? $arguments[0] : null;

            if ($name === 'websearch_to_tsquery' && count($arguments) > 2) {
                throw $this->tree->error($node, "websearch_to_tsquery('simple', '…') takes one search (docs/search.md).");
            }

            if (!$config instanceof Literal || !is_string($config->value) || preg_match('/^[a-z_][a-z0-9_]*$/', $config->value) !== 1) {
                throw $this->tree->error($node, sprintf("%s('simple', …) or another configuration by name ('russian'): "
                    . "without one PostgreSQL takes the server's (docs/search.md).", $name));
            }

            if ($name === 'to_tsvector') {
                // to_tsvector('simple', title, body): ours — the texts as one document, NULL as none, no phrase
                // across them; PostgreSQL's own to_tsvector(a) || to_tsvector(b) is NULL when one is NULL
                return new \EugeneErg\Preparer\Expression\Function\TextVector($config->value, ...array_slice($arguments, 1));
            }

            return $arguments[1] instanceof Literal && is_string($arguments[1]->value)
                ? new \EugeneErg\Preparer\Expression\Function\TextQuery(\EugeneErg\Preparer\Expression\TextSearch::parse($arguments[1]->value, $config->value))
                : throw $this->tree->error($node, "websearch_to_tsquery('simple', '…') takes the search as text known now — '…', {Sql::value(\$s)} or :q given in the bindings: it is read when the query is built (docs/search.md).");
        }

        return match ($name) {
            'coalesce' => new Coalesce(...Number::among(...$arguments)),
            'concat' => $this->builder->expressions->joined($node, ...$arguments),
            // lower(range), upper(range): its ends, as PostgreSQL's; of a string — LOWER / UPPER
            'lower' => match ($first->sqlType()) {
                SqlType::Range => (new RangeType($first))->lower()->expression,
                SqlType::MultiRange => (new MultiRangeType($first))->lower()->expression,
                default => new Lower(...$arguments),
            },
            'upper' => match ($first->sqlType()) {
                SqlType::Range => (new RangeType($first))->upper()->expression,
                SqlType::MultiRange => (new MultiRangeType($first))->upper()->expression,
                default => new Upper(...$arguments),
            },
            'int4range', 'int8range', 'numrange', 'daterange', 'tsrange', 'tstzrange' => $this->range($node, $name, $arguments),
            'int4multirange', 'int8multirange', 'nummultirange', 'datemultirange', 'tsmultirange', 'tstzmultirange', 'multirange' => $this->multirange($node, $name, $arguments),
            'network', 'broadcast', 'netmask', 'hostmask' => $first->sqlType() === SqlType::Inet
                ? (new InetType($first))->{$name}()->expression : throw $this->tree->error($node, strtoupper($name) . ' takes an address: CAST(x AS inet) (docs/inet.md).'),
            'set_masklen' => $first->sqlType() === SqlType::Inet && in_array(($arguments[1] ?? $first)->sqlType(), [SqlType::Integer, SqlType::Numeric], true)
                ? (new InetType($first))->withMasklen(new NumericType($arguments[1] ?? $first))->expression
                : throw $this->tree->error($node, 'SET_MASKLEN takes an address and a number: set_masklen(ip, 16) (docs/inet.md).'),
            'host', 'masklen', 'family' => $first->sqlType() === SqlType::Inet
                ? (new InetType($first))->{$name}()->expression : throw $this->tree->error($node, strtoupper($name) . ' takes an address: CAST(x AS inet) (docs/inet.md).'),
            'range_merge' => $first->sqlType() === SqlType::MultiRange ? (new MultiRangeType($first))->merge()->expression : throw $this->tree->error($node, 'RANGE_MERGE takes a multirange (docs/ranges.md).'),
            'isempty' => $first->sqlType() === SqlType::MultiRange ? (new MultiRangeType($first))->isEmpty()->expression : $this->rangeOf($node, $first)->isEmpty()->expression,
            'lower_inc' => $this->rangeOf($node, $first)->lowerIn()->expression,
            'upper_inc' => $this->rangeOf($node, $first)->upperIn()->expression,
            'lower_inf' => $this->rangeOf($node, $first)->lowerEndless()->expression,
            'upper_inf' => $this->rangeOf($node, $first)->upperEndless()->expression,
            'length', 'char_length' => new Length(...$arguments),
            'random', 'rand' => new Random(),
            'gen_random_uuid' => new NewUuid(false),
            'uuidv7' => new NewUuid(true),
            'md5', 'sha1', 'sha2' => $this->hash($node, $name, $first, $arguments[1] ?? null),
            'repeat', 'split_part', 'string_to_array', 'array_to_string', 'concat_ws', 'translate', 'initcap', 'encode', 'decode', 'octet_length', 'ascii' => $this->text($node, $name, $arguments),
            'pi', 'gcd', 'lcm', 'factorial', 'width_bucket', 'bit_count', 'to_hex', 'chr' => $this->counted($node, $name, $arguments),
            'now', 'current_timestamp' => new Now(),
            'current_date' => $call(Func::CurrentDate, SqlType::DateTime),
            'current_time' => $call(Func::CurrentTime, SqlType::Time),
            'current_user' => $call(Func::CurrentUser, SqlType::String),
            'localtimestamp', 'make_date', 'make_timestamp', 'to_timestamp', 'last_day', 'date_bin' => $this->date($node, $name, $arguments),
            'round' => $call(Func::Round, SqlType::Numeric, ...$arguments),
            'greatest', 'least' => $call(Func::from($name), \EugeneErg\Preparer\Expression\Function\Widest::of(...Number::among(...$arguments)), ...Number::among(...$arguments)),
            'abs' => $call(Func::Abs, $first->sqlType(), ...$arguments),
            'nullif' => $call(Func::Nullif, $first->sqlType(), ...$this->builder->expressions->numbers($node, $first, $arguments[1] ?? $first)),
            'floor', 'ceil', 'trunc' => $this->said($node, fn (): Expression => NumericType::cutting($name === 'trunc' ? Func::Truncate : Func::from($name), $first, isset($arguments[1]) ? $this->whole($node, $arguments[1]) : 0)),
            'mod' => $call(Func::Mod, SqlType::Numeric, ...$arguments),
            'root' => $this->said($node, fn (): Expression => (new NumericType($first))->root($this->whole($node, $arguments[1]))->expression),
            'power', 'sqrt', 'exp', 'ln', 'log', 'sin', 'cos', 'tan', 'asin', 'acos', 'atan', 'atan2', 'degrees', 'radians' => $call(Func::from($name), SqlType::Float, ...$arguments),
            'sign', 'grouping' => $call(Func::from($name), SqlType::Integer, ...$arguments),
            'date_trunc' => new Call(Func::DateTrunc, SqlType::DateTime, $this->tree->unit($node, $first)->value, $arguments[1]),
            'date_diff' => $this->diff($node, $this->tree->unit($node, $first)->value, $arguments[2], $arguments[1]),
            // ours: to − from as months and time (docs/intervals.md); not PostgreSQL's age(), which counts otherwise
            'date_interval' => new Call(Func::Diff, SqlType::Interval, 'interval', $arguments[1], $arguments[0]),
            'json_array_length' => (new JsonType($this->builder->json->json($node, $first)))->length()->expression,
            'json_keys' => (new JsonType($this->builder->json->json($node, $first)))->keys()->expression,
            'json_strip_nulls' => (new JsonType($this->builder->json->json($node, $first)))->stripNulls()->expression,
            'jsonb_typeof', 'json_typeof' => (new JsonType($this->builder->json->json($node, $first)))->kind()->expression,
            'cardinality' => $this->builder->arrays->array($node, $first)->count()->expression,
            'array_max_cardinality' => $this->builder->arrays->array($node, $first)->maxCount()->expression,
            'trim_array' => $this->builder->arrays->array($node, $first)->trim(new NumericType($arguments[1]))->expression,
            'regexp_like' => new Call(Func::RegexMatch, SqlType::Boolean, $this->tree->caseFlag($node, $arguments[2] ?? null), $arguments[0], $arguments[1]),
            'regexp_substr' => new Call(Func::RegexSubstr, SqlType::String, $this->tree->caseFlag($node, $arguments[2] ?? null), $arguments[0], $arguments[1]),
            'regexp_replace' => new Call(
                Func::RegexReplace,
                SqlType::String,
                $this->tree->caseFlag($node, $arguments[3] ?? null) . ($arguments[2] instanceof Literal && is_string($arguments[2]->value)
                    ? $arguments[2]->value
                    : throw $this->tree->error($node, 'REGEXP_REPLACE takes its replacement as text: $1 is a group, $0 the match.')),
                $arguments[0],
                $arguments[1],
            ),
            'datediff' => $this->diff(
                $node,
                'day',
                new Call(Func::DateTrunc, SqlType::DateTime, 'day', $arguments[0]),
                new Call(Func::DateTrunc, SqlType::DateTime, 'day', $arguments[1]),
            ), // calendar days, as MySQL's DATEDIFF
            default => $call(Func::from($name), SqlType::String, ...$arguments),
        };
    }

    /** @param list<Expression> $arguments */
    private function counted(Node $node, string $name, array $arguments): Expression
    {
        $of = array_map(fn (Expression $e): NumericType => in_array($e->sqlType(), [SqlType::Integer, SqlType::Numeric, SqlType::Float, SqlType::Unknown], true)
            ? new NumericType($e)
            : throw $this->tree->error($node, sprintf('%s takes numbers.', strtoupper($name))), $arguments);
        // a number known now is checked now
        $known = static fn (int $i): NumericType|int => $arguments[$i] instanceof Literal && is_int($arguments[$i]->value) ? $arguments[$i]->value : $of[$i];

        return $this->said($node, fn (): Expression => (match ($name) {
            'pi' => \EugeneErg\Preparer\Sql::pi(),
            'gcd' => $of[0]->gcd($of[1]),
            'lcm' => $of[0]->lcm($of[1]),
            'factorial' => $of[0]->factorial(),
            'width_bucket' => $of[0]->widthBucket($of[1], $of[2], $known(3)),
            'bit_count' => $of[0]->bitCount(),
            'to_hex' => $of[0]->toHex(),
            default => \EugeneErg\Preparer\Sql::chr($known(0)),
        })->expression);
    }

    /** @param list<Expression> $arguments */
    private function date(Node $node, string $name, array $arguments): Expression
    {
        $of = fn (Expression $e, SqlType ...$types): Expression => in_array($e->sqlType(), [...$types, SqlType::Unknown], true)
            ? $e
            : throw $this->tree->error($node, sprintf('%s takes %s.', strtoupper($name), in_array(SqlType::DateTime, $types, true) ? 'a date' : (in_array(SqlType::Duration, $types, true) ? "an interval of days, hours, minutes and seconds first: INTERVAL '15' MINUTE" : 'numbers')));
        $numbers = in_array($name, ['make_date', 'make_timestamp', 'to_timestamp'], true)
            ? array_map(static fn (Expression $e): NumericType => new NumericType($of($e, SqlType::Integer, SqlType::Numeric, SqlType::Float)), $arguments)
            : [];

        return $this->said($node, fn (): Expression => (match ($name) {
            'localtimestamp' => \EugeneErg\Preparer\Sql::localTimestamp(),
            'make_date' => \EugeneErg\Preparer\Sql::makeDate(...$numbers),
            'make_timestamp' => \EugeneErg\Preparer\Sql::makeTimestamp(...$numbers),
            'to_timestamp' => $numbers[0]->toTimestamp(),
            'last_day' => (new DateTimeType($of($arguments[0], SqlType::DateTime)))->lastDay(),
            default => (new DateTimeType($of($arguments[1], SqlType::DateTime)))->dateBin(new DurationType($of($arguments[0], SqlType::Duration)), new DateTimeType($of($arguments[2], SqlType::DateTime))),
        })->expression);
    }

    /** @param list<Expression> $arguments */
    public function text(Node $node, string $name, array $arguments): Expression
    {
        $text = fn (int $i): StringType => in_array($arguments[$i]->sqlType(), [SqlType::String, SqlType::Unknown], true)
            ? new StringType($arguments[$i])
            : throw $this->tree->error($node, sprintf('%s is of texts: CAST(x AS text).', strtoupper($name)));
        // a number known now is checked now
        $number = static fn (int $i): NumericType|int => $arguments[$i] instanceof Literal && is_int($arguments[$i]->value) ? $arguments[$i]->value : new NumericType($arguments[$i]);
        $encoding = fn (): Encoding => ($arguments[1] instanceof Literal && is_string($arguments[1]->value) ? Encoding::tryFrom(strtolower($arguments[1]->value)) : null)
            ?? throw $this->tree->error($node, sprintf("%s(x, 'hex') or 'base64': which one is written out.", strtoupper($name)));

        return $this->said($node, fn (): Expression => (match ($name) {
            'repeat' => $text(0)->repeat($number(1)),
            'split_part' => $text(0)->splitPart($text(1), $number(2)),
            'string_to_array' => $text(0)->split($text(1)),
            'array_to_string' => $this->builder->arrays->array($node, $arguments[0])->toString($text(1), $this->nothing($node, $arguments[2] ?? null)),
            'concat_ws' => \EugeneErg\Preparer\Sql::concatWs($text(0), ...array_map(static fn (Expression $e): StringType => new StringType($e), array_slice(\EugeneErg\Preparer\Expression\Cast::texts(...$arguments), 1))),
            'overlay' => $text(0)->overlay($text(1), $number(2), isset($arguments[3]) ? $number(3) : null),
            'translate' => $text(0)->translate($text(1), $text(2)),
            'initcap' => $text(0)->initcap(),
            'ascii' => $text(0)->ascii(),
            'encode' => $text(0)->encode($encoding()),
            'decode' => $text(0)->decode($encoding()),
            default => $text(0)->octetLength(),
        })->expression);
    }

    /** ARRAY_TO_STRING(a, ',', '-'): what is written for NULL. */
    private function nothing(Node $node, ?Expression $written): ?string
    {
        return match (true) {
            $written === null => null,
            $written instanceof Literal && is_string($written->value) => $written->value,
            default => throw $this->tree->error($node, "ARRAY_TO_STRING(a, ',', '-'): what stands for NULL is written out."),
        };
    }

    private function hash(Node $node, string $name, Expression $value, ?Expression $bits): Expression
    {
        if (!in_array($value->sqlType(), [SqlType::String, SqlType::Unknown], true)) {
            throw $this->tree->error($node, sprintf('%s is of a text: CAST(x AS text).', strtoupper($name)));
        }

        $of = new StringType($value);

        if ($name === 'sha2' && !($bits instanceof Literal && is_int($bits->value))) {
            throw $this->tree->error($node, 'SHA2(x, 256): the bits are written as a number.');
        }

        try {
            $hash = match ($name) {
                'md5' => $of->md5(),
                'sha1' => $of->sha1(),
                default => $of->sha2($bits instanceof Literal ? (int) $bits->value : 256),
            };
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }

        return $hash->expression;
    }

    /** The whole-unit difference a − b (docs/functions.md): DATEDIFF counts days, TIMESTAMPDIFF(unit, b, a) the rest. */
    public function diff(Node $node, string $unit, Expression $a, Expression $b): Expression
    {
        return new Call(Func::Diff, SqlType::Integer, $unit, $a, $b);
    }

    /** TRIM([LEADING | TRAILING | BOTH] FROM x): spaces from the start, the end or both. */
    public function trimFrom(Node $node, Scope $scope): Expression
    {
        $side = $node->get('side');
        $fn = match ($side instanceof Token ? strtolower($side->value) : 'both') {
            'leading' => Func::Ltrim,
            'trailing' => Func::Rtrim,
            default => Func::Trim,
        };

        return new Call($fn, SqlType::String, null, $this->builder->expressions->expr($this->tree->nodes($node)[0], $scope));
    }

    /** SUBSTRING_REGEX(pattern [FLAG f] IN x): the first match; TRANSLATE_REGEX(… IN x [WITH r]): every match replaced. */
    public function regexFunction(Node $node, Scope $scope): Expression
    {
        $parts = array_values(array_filter($this->tree->nodes($node), static fn (Node $n): bool => !in_array($n->name, ['flag', 'with'], true)));
        $pattern = $this->builder->expressions->expr($parts[0], $scope);
        $subject = $this->builder->expressions->expr($parts[1], $scope);
        $flagNode = $this->tree->first($node, 'flag', false);
        $flag = $this->tree->caseFlag($node, $flagNode === null ? null : $this->builder->expressions->expr($this->tree->nodes($flagNode)[0], $scope));

        if (strtolower($this->tree->token($node, 'function')->value) === 'substring_regex') {
            return new Call(Func::RegexSubstr, SqlType::String, $flag, $subject, $pattern);
        }

        $with = $this->tree->first($node, 'with', false);
        $replacement = $with === null ? new Literal('') : $this->builder->expressions->expr($this->tree->nodes($with)[0], $scope);

        return new Call(
            Func::RegexReplace,
            SqlType::String,
            $flag . ($replacement instanceof Literal && is_string($replacement->value)
                ? $replacement->value
                : throw $this->tree->error($node, 'TRANSLATE_REGEX takes its replacement as text: $1 is a group, $0 the match.')),
            $subject,
            $pattern,
        );
    }

    /**
     * int4range(1, 10, '[]'): a range of these ends, as PostgreSQL's (docs/ranges.md); the bounds a literal.
     *
     * @param list<Expression> $arguments
     */
    private function range(Node $node, string $name, array $arguments): Expression
    {
        $bounds = $arguments[2] ?? new Literal('[)');

        if (!$bounds instanceof Literal || !is_string($bounds->value) || \EugeneErg\Preparer\Enum\Bounds::tryFrom($bounds->value) === null) {
            throw $this->tree->error($node, "The bounds of a range are a literal: '[)', '[]', '()' or '(]'.");
        }

        $element = match ($name) {
            'int4range' => ColumnType::integer(),
            'int8range' => ColumnType::bigInt(),
            'numrange' => ColumnType::numeric(),
            'daterange' => ColumnType::date(),
            'tsrange' => ColumnType::dateTime(),
            default => ColumnType::dateTime(timeZone: true),
        };
        $end = static fn (Expression $e): ?AbstractType => $e instanceof Literal && $e->value === null ? null : AbstractType::of($e);

        return RangeType::make($end($arguments[0]), $end($arguments[1]), \EugeneErg\Preparer\Enum\Bounds::from($bounds->value), $element)->expression;
    }

    public function multirangeArithmetic(Node $node, string $op, Expression $left, Expression $right): Expression
    {
        $multi = fn (Expression $e): MultiRangeType => match ($e->sqlType()) {
            SqlType::MultiRange => new MultiRangeType($e),
            SqlType::Range => (new RangeType($e))->multi(),
            default => throw $this->tree->error($node, 'Multiranges are joined with ranges and multiranges: + union, * intersection, - difference (docs/ranges.md).'),
        };

        try {
            return (match ($op) {
                '+' => $multi($left)->union($multi($right)),
                '*' => $multi($left)->intersect($multi($right)),
                '-' => $multi($left)->minus($multi($right)),
                default => throw $this->tree->error($node, 'Multiranges are joined with ranges and multiranges: + union, * intersection, - difference (docs/ranges.md).'),
            })->expression;
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    /**
     * int4multirange(r, …), multirange(r): the multirange of these ranges (docs/ranges.md).
     *
     * @param list<Expression> $arguments
     */
    private function multirange(Node $node, string $name, array $arguments): Expression
    {
        $element = match ($name) {
            'int4multirange' => ColumnType::integer(),
            'int8multirange' => ColumnType::bigInt(),
            'nummultirange' => ColumnType::numeric(),
            'datemultirange' => ColumnType::date(),
            'tsmultirange' => ColumnType::dateTime(),
            'tstzmultirange' => ColumnType::dateTime(timeZone: true),
            default => null,
        };

        try {
            return MultiRangeType::make($element, ...array_map(fn (Expression $e): RangeType => $this->rangeOf($node, $e), $arguments))->expression;
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    /** @return RangeType<AbstractType> */
    private function rangeOf(Node $node, Expression $expression): RangeType
    {
        return $expression->sqlType() === SqlType::Range ? new RangeType($expression) : throw $this->tree->error($node, 'A range is wanted here (docs/ranges.md).');
    }

    /**
     * ST_Distance(circle, point)…: of a circle or an endless line (docs/geometry.md).
     *
     * @param list<Expression> $arguments
     */
    private function round(Node $node, string $name, array $arguments): Expression
    {
        $a = AbstractType::of($arguments[0]);
        $b = isset($arguments[1]) ? AbstractType::of($arguments[1]) : null;
        $refused = strtoupper($name) . ': a circle and an endless line meet points of a plane (docs/geometry.md).';

        if ($a instanceof \EugeneErg\Preparer\Type\CircleType && $name === 'st_area') {
            return $a->area()->expression;
        }

        if (!$a instanceof \EugeneErg\Preparer\Type\PlaneFigureType || !$b instanceof \EugeneErg\Preparer\Type\PlaneFigureType && !$b instanceof GeometryType) {
            throw $this->tree->error($node, $refused);
        }

        try {
            return match ($name) {
                'st_distance' => $a->distance($b)->expression,
                'st_contains' => $a->contains($b)->expression,
                'st_within' => $a->within($b)->expression,
                'st_intersects' => $a->intersects($b)->expression,
                'st_dwithin' => $a->withinDistance($b, new NumericType($arguments[2]))->expression,
                default => throw $this->tree->error($node, $refused),
            };
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    /** Digits, a degree: known when the query is written */
    private function whole(Node $node, Expression $value): int
    {
        return $value instanceof Literal && is_int($value->value) ? $value->value : throw $this->tree->error($node, 'The second argument is a whole number written in place: FLOOR(x, 2), ROOT(x, 3).');
    }

    /**
     * What an object refuses, said where it is written.
     *
     * @param \Closure(): Expression $make
     */
    private function said(Node $node, \Closure $make): Expression
    {
        try {
            return $make();
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }
}
