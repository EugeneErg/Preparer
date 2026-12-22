<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\DatePart;
use EugeneErg\Preparer\Enum\Dimension;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\Nulls;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Enum\SetOperator;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\ConstraintKind;
use EugeneErg\Preparer\Schema\TypeKind;

final class PostgresDialect implements Dialect
{
    use PostgresReading;

    /**
     * @param bool $questionMarks "?" instead of $1, $2…: PDO takes only "?" and numbers them itself
     * @param string $version the server's, for what came later (WITH INHERIT FALSE from 16)
     */
    public function __construct(private readonly bool $questionMarks = false, private readonly string $version = '16.0')
    {
    }

    public function family(): string
    {
        return 'postgres';
    }

    public function atLeast(string $version): bool
    {
        return version_compare($this->version, $version, '>=');
    }

    public function quote(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    public function placeholder(int $number): string
    {
        return $this->questionMarks ? '?' : '$' . $number;
    }

    public function castType(SqlType $type): string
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
    public function arraySort(string $array, \EugeneErg\Preparer\Expression\ArrayOf $of): string
    {
        // jsonb sorts a shorter array first whatever its elements: by rows of inner arrays instead
        if ($of->nested()) {
            return PostgresArrays::sortKey($of->matrix ? PostgresArrays::matrixToJson($array, $of) : $array, $of->matrix ? $of->free() : $of);
        }

        return $array;
    }

    public function semijoin(string $query): string
    {
        return $query;
    }

    public function unnest(array $arrays, array $of, string $alias, array $values, string $ordinality): string
    {
        return PostgresArrays::unnest($arrays, $of, $alias, $values, $ordinality);
    }

    public function arrayType(\EugeneErg\Preparer\Expression\ArrayOf $of): string
    {
        return PostgresArrays::type($of);
    }

    public function arrayValue(array $elements, \EugeneErg\Preparer\Expression\ArrayOf $of): string
    {
        return PostgresArrays::value($elements, $of);
    }

    public function divide(string $left, string $right): string
    {
        return "CAST($left AS numeric) / $right";
    }

    public function length(string $value): string
    {
        return "LENGTH($value)";
    }

    public function concat(array $parts): string
    {
        return implode(' || ', $parts);
    }

    /** EXTRACT gives numeric in PostgreSQL (seconds with fractions): the whole part, as in MySQL. */
    public function extract(DatePart $part, string $value): string
    {
        return "CAST(FLOOR(EXTRACT({$part->value} FROM $value)) AS integer)";
    }

    public function deleteFrom(string $table, string $alias): string
    {
        return 'DELETE FROM ' . $table . ' AS ' . $alias;
    }

    public function limitOffset(?int $limit, int $offset): string
    {
        return ($limit === null ? '' : ' LIMIT ' . $limit) . ($offset === 0 ? '' : ' OFFSET ' . $offset);
    }

    public function values(array $rows, array $columns): array
    {
        return [
            '(VALUES ' . implode(', ', array_map(static fn (array $r): string => '(' . implode(', ', $r) . ')', $rows)) . ')',
            ' (' . implode(', ', array_map($this->quote(...), $columns)) . ')',
        ];
    }

    /** jsonb keeps numbers as written. */
    public function exactJson(string $value, string $text): string
    {
        return 'CAST(' . $value . ' AS ' . $this->castType(SqlType::Json) . ')';
    }

    public function literal(int|float|string|bool|null $value): string
    {
        return Literals::write($value, static fn (string $s): string => "'" . str_replace("'", "''", $s) . "'");
    }

    public function columnType(ColumnType $type): string
    {
        // a type of the database's own, read from it: made as it was
        if (self::native($type)) {
            return (string) $type->raw;
        }

        return match ($type->kind) {
            TypeKind::Integer => match (true) {
                // the nearest type that holds the range; typeCheck() keeps the rest
                $type->bytes === 8 && $type->unsigned => 'numeric(20, 0)',
                $type->bytes === 8 || ($type->bytes === 4 && $type->unsigned) => 'bigint',
                $type->bytes <= 2 && !($type->bytes === 2 && $type->unsigned) => 'smallint',
                default => 'integer',
            },
            TypeKind::Decimal => sprintf('numeric(%d, %d)', $type->precision, $type->scale),
            TypeKind::Float => $type->bytes === 4 ? 'real' : 'double precision',
            TypeKind::String => $this->stringType($type),
            TypeKind::Boolean => 'boolean',
            TypeKind::Date => 'date',
            TypeKind::Time => ($type->fraction === 6 ? 'time' : sprintf('time(%d)', $type->fraction)) . ($type->timeZone ? ' with time zone' : ''),
            TypeKind::DateTime => match (true) {
                $type->fraction === 6 => $type->timeZone ? 'timestamptz' : 'timestamp',
                default => sprintf('timestamp(%d)', $type->fraction) . ($type->timeZone ? ' with time zone' : ''),
            },
            TypeKind::Json => $type->verbatim ? 'json' : 'jsonb',
            TypeKind::Months => 'interval year to month',
            TypeKind::Duration => 'interval day to second(6)',
            TypeKind::Interval => 'interval',
            // an array of arrays is jsonb: T[] can only be a matrix
            TypeKind::Range => PostgresRanges::columnType($type->element ?? throw new \LogicException('A range without ends.')),
            TypeKind::MultiRange => PostgresRanges::columnType($type->element ?? throw new \LogicException('A range without ends.'), true),
            TypeKind::Array => match (true) {
                // a matrix: T[] of two dimensions (docs/arrays.md)
                $type->matrix => $this->columnType($type->element->element ?? throw new \LogicException('A matrix without elements.')) . '[]',
                $type->element?->kind === TypeKind::Array => 'jsonb',
                default => $this->columnType($type->element ?? throw new \LogicException('An array without elements.')) . '[]',
            },
            TypeKind::Uuid => 'uuid',
            TypeKind::Bytes => 'bytea',
            TypeKind::Year => 'smallint',
            TypeKind::Bits => sprintf('bit(%d)', $type->length),
            TypeKind::Money => 'money',
            TypeKind::Macaddr => $type->bytes === 8 ? 'macaddr8' : 'macaddr',
            TypeKind::Inet => 'inet',
            TypeKind::Cidr => 'cidr',
            TypeKind::TextVector => 'tsvector',
            TypeKind::Point, TypeKind::SolidPolygon, TypeKind::Path, TypeKind::Segment, TypeKind::Box, TypeKind::Circle, TypeKind::Line => $type->sqlType()->value, // point, polygon, path, lseg, box
            // PostGIS: geometry(Point, 4326); geography only as read from a database
            // of any dimension — geometry alone: PostGIS names no such type, a CHECK holds the rest (typeCheck)
            TypeKind::Geometry => ($type->geography ? 'geography' : 'geometry') . ($type->dimension === Dimension::Any || $type->shape === null && $type->srid === null && $type->dimension === Dimension::XY ? ''
                : '(' . ($type->shape ?? 'Geometry') . $type->dimension->suffix() . ($type->srid === null ? '' : ', ' . $type->srid) . ')'),
            // its own enum (docs/ddl.md, Т1); as text and a CHECK where it cannot be one (citext) or was made so
            TypeKind::Enum => self::nativeEnum($type) ? $this->enumType($type) : ($type->caseInsensitive ? 'citext' : 'text'),
            // an array of its own enum: PostgreSQL has no set (docs/set.md)
            TypeKind::Set => $this->enumType($type) . '[]',
            TypeKind::Raw => (string) $type->raw,
        };
    }

    /**
     * to_tsvector(config, text) @@ the search of phraseto_tsquery terms (docs/search.md). One column is
     * searched as it is, for an index on to_tsvector(config, column) to serve; NULL is no match. The
     * configuration is written in, not bound: only so does the index's expression match.
     */
    public function textMatch(array $texts, \EugeneErg\Preparer\Expression\TextSearch $search, \Closure $param, bool $columns): string
    {
        if ($search->isEmpty()) {
            return 'FALSE';
        }

        return '(' . $this->tsVector($texts, $search->language) . ' @@ (' . $this->tsQuery($search, $param) . ') AND '
            . (count($texts) === 1 ? $texts[0] . ' IS NOT NULL' : '(' . implode(' IS NOT NULL OR ', $texts) . ' IS NOT NULL)') . ')';
    }

    /**
     * The document: to_tsvector of one text; of several, each with NULL as '' and a lexeme | between them,
     * then taken out (ts_delete): its position stays empty, so no phrase runs from one text into the next,
     * as in MySQL (docs/search.md).
     *
     * @param non-empty-list<string> $texts
     */
    public static function tsVector(array $texts, string $language): string
    {
        if (count($texts) === 1) {
            return "to_tsvector('$language', $texts[0])";
        }

        return 'ts_delete(' . implode(" || '''|'':1'::tsvector || ", array_map(static fn (string $t): string => "to_tsvector('$language', COALESCE($t, ''))", $texts)) . ", '|')";
    }

    /**
     * The search as a tsquery of phraseto_tsquery terms joined by && !! ||.
     *
     * @param \Closure(string): string $param
     */
    private function tsQuery(\EugeneErg\Preparer\Expression\TextSearch $search, \Closure $param): string
    {
        $config = "'" . $search->language . "'";
        $branches = array_map(
            static fn (array $branch): string => implode(' && ', array_map(
                static fn (array $term): string => ($term['negated'] ? '(!! ' : '') . "phraseto_tsquery($config, CAST(" . $param($term['text']) . ' AS text))' . ($term['negated'] ? ')' : ''),
                $branch,
            )),
            $search->branches,
        );

        return count($branches) === 1 ? $branches[0] : '(' . implode(') || (', $branches) . ')';
    }

    /** regexp_count from PostgreSQL 15, a count of regexp_matches below. */
    public function textScore(array $texts, \EugeneErg\Preparer\Expression\TextSearch $search, \Closure $param, string $measure): string
    {
        if ($measure === 'rank') {
            return $search->isEmpty()
                ? 'CAST(0 AS real)'
                : 'COALESCE(ts_rank(' . $this->tsVector($texts, $search->language) . ', (' . $this->tsQuery($search, $param) . ')), 0)';
        }

        if ($search->language !== 'simple') {
            throw new \LogicException('occurrences() counts words as they are: a language is for search() and rank() (docs/search.md).');
        }

        $counts = [];

        foreach ($search->needed() as $words) {
            foreach ($texts as $text) {
                $pattern = $param('(?<![[:alnum:]_])' . implode('[^[:alnum:]_]+', $words) . '(?![[:alnum:]_])');
                $counts[] = version_compare($this->version, '15', '>=')
                    ? "COALESCE(regexp_count($text, $pattern, 1, 'i'), 0)"
                    : "(SELECT CAST(count(*) AS integer) FROM regexp_matches($text, $pattern, 'gi'))";
            }
        }

        return $counts === [] ? '0' : '(' . implode(' + ', $counts) . ')';
    }

    public function searchSeesUncommitted(): bool
    {
        return true;
    }

    public function vectorSearch(string $vector, \EugeneErg\Preparer\Expression\TextSearch $search, \Closure $param, bool $rank): string
    {
        if ($search->isEmpty()) {
            return $rank ? 'CAST(0 AS real)' : 'FALSE';
        }

        $query = $this->tsQuery($search, $param);

        // AND … IS NOT NULL rather than COALESCE: a GIN index of the column still serves
        return $rank ? "COALESCE(ts_rank($vector, ($query)), 0)" : "($vector @@ ($query) AND $vector IS NOT NULL)";
    }

    /**
     * A function of figures (docs/geometry.md). On the Earth (SRID 4326) PostGIS's geometry measures degrees on
     * a plane: geography measures metres on the ellipsoid, with edges along the Earth, as MySQL does. Where
     * the SRID is known only when run, both, by ST_SRID.
     *
     * @param list<string> $args
     */
    private function geo(Func $fn, ?string $option, array $args): string
    {
        [$a, $b] = array_pad($args, 2, 'NULL');

        if ($option === 'points') {
            return self::pointCall($fn, $a, $b, $args[2] ?? 'NULL');
        }

        // another dimension than said fails: PostGIS would give NULL for a height, and take a missing one for any
        if ($fn === Func::GeoAs) {
            return "CASE WHEN ST_Zmflag($a) = " . ['XY' => 0, 'XYM' => 1, 'XYZ' => 2, 'XYZM' => 3][(string) $option]
                . " THEN $a ELSE CAST('not a figure $option: ' || ST_AsEWKT($a) AS geometry) END";
        }

        if ($fn === Func::GeoFlat) {
            return "ST_Force2D($a)";
        }

        if ($fn === Func::GeoDistance3d) {
            $distance = "ST_3DDistance($a, $b)";

            return $option === 'plane' ? $distance : "CASE WHEN ST_SRID($a) = 4326 THEN CAST('no distance with a height on the Earth: ' || ST_AsEWKT($a) AS double precision) ELSE $distance END";
        }

        $g = static fn (string $x): string => "CAST($x AS geography)";
        $earth = match ($fn) {
            Func::GeoDistance => "ST_Distance({$g($a)}, {$g($b)})",
            // a sphere of the radius MySQL is given too: the same to a millimetre
            Func::GeoSphereDistance => "ST_Distance({$g($a)}, {$g($b)}, false)",
            Func::GeoArea => "ST_Area({$g($a)})",
            Func::GeoLength => "ST_Length({$g($a)})",
            // ST_Contains has no geography: covered, and not by the boundary alone — the boundary is no inside
            Func::GeoContains => "(ST_Covers({$g($a)}, {$g($b)}) AND NOT ST_Covers({$g("ST_Boundary($a)")}, {$g($b)}))",
            Func::GeoIntersects => "ST_Intersects({$g($a)}, {$g($b)})",
            // a GiST index of the column's geography serves it (spatialIndex)
            Func::GeoWithinDistance => "ST_DWithin({$g($a)}, {$g($b)}, {$args[2]})",
            default => null,
        };
        $plane = match ($fn) {
            Func::GeoDistance => "ST_Distance($a, $b)",
            Func::GeoSphereDistance => null,
            Func::GeoArea => "ST_Area($a)",
            Func::GeoLength => "ST_Length($a)",
            Func::GeoContains => "ST_Contains($a, $b)",
            Func::GeoIntersects => "ST_Intersects($a, $b)",
            Func::GeoWithinDistance => "ST_DWithin($a, $b, {$args[2]})",
            Func::GeoX => "ST_X($a)",
            Func::GeoY => "ST_Y($a)",
            Func::GeoSrid => "ST_SRID($a)",
            Func::GeoZ => "ST_Z($a)",
            Func::GeoM => "ST_M($a)",
            default => throw new \LogicException('Not a function of figures: ' . $fn->value),
        };

        return match (true) {
            $earth === null || $option === 'plane' => $plane ?? throw new PlacementException(PlacementError::FeatureNotSupported, 'sphereDistance() is on the Earth: SRID 4326 (docs/geometry.md).'),
            $option === 'earth' || $plane === null => $earth,
            default => "CASE WHEN ST_SRID($a) = 4326 THEN $earth ELSE $plane END",
        };
    }

    /** A point of a plane or a solid polygon, text in queries, as PostgreSQL's own: a column as it is, for its index to serve. */
    private static function own(string $sql, string $type): string
    {
        return preg_match('/^CAST\(((?:"(?:[^"]|"")+"\.)?"(?:[^"]|"")+") AS text\)$/', $sql, $m) === 1 ? $m[1] : "CAST($sql AS $type)";
    }

    /** A figure of a plane, its text, from its points x y,x y,…: ((x,y),(x,y)) or, of an open path and a segment, [(x,y),(x,y)]. */
    private static function planeValue(string $points, string $kind): string
    {
        // x y,r 0 and a b,c 0 (docs/geometry.md)
        if ($kind === 'circle' || $kind === 'line') {
            return "CAST(CAST(regexp_replace(CAST($points AS text), '^([^ ]+) ([^,]+),([^ ]+) .*$', '" . ($kind === 'circle' ? '<(\\1,\\2),\\3>' : '{\\1,\\2,\\3}') . "') AS $kind) AS text)";
        }

        $round = in_array($kind, ['polygon', 'box', 'closed'], true);
        $text = ($round ? "'(('" : "'[('") . " || replace(replace(CAST($points AS text), ',', '),('), ' ', ',') || " . ($round ? "'))'" : "')]'");

        return match ($kind) {
            'polygon' => "CAST(CAST($text AS polygon) AS text)",
            'box' => "CAST(CAST(CAST($text AS polygon) AS box) AS text)", // around its four corners
            'segment' => "CAST(CAST($text AS lseg) AS text)",
            default => "CAST(CAST($text AS path) AS text)",
        };
    }

    /**
     * Functions of a circle and an endless line, by PostgreSQL's own. Its operators take what is a hair farther
     * (1e-6): they are for a GiST index of circles, the numbers decide.
     *
     * @param list<string> $args
     */
    private static function roundCall(Func $fn, ?string $option, array $args): string
    {
        if ($fn === Func::LineDistance) {
            return '(' . self::own($args[0], 'line') . ' <-> ' . self::own($args[1], 'point') . ')';
        }

        $c = self::own($args[0], 'circle');
        $other = isset($args[1]) ? self::own($args[1], (string) $option) : '';
        $round = $option === 'circle';
        $far = '(' . ($round ? "center($c) <-> center($other)" : "center($c) <-> $other") . ')';
        $circle = static fn (string $radius): string => $round ? "circle(center($other), radius($other) + $radius)" : "circle($other, $radius)";
        $n = 'CAST(' . ($args[2] ?? '0') . ' AS double precision)';

        return match ($fn) {
            Func::CircleCenter => "CAST(center($c) AS text)",
            Func::CircleRadius => "radius($c)",
            Func::CircleArea => "area($c)",
            Func::CircleContains => $round ? "($c @> $other AND $far + radius($other) <= radius($c))" : "($c @> {$circle('0')} AND $far < radius($c))",
            Func::CircleDistance => "GREATEST($far - radius($c)" . ($round ? " - radius($other)" : '') . ', 0)',
            Func::CircleWithin => "($c && {$circle($n)} AND $far <= radius($c) + " . ($round ? "radius($other) + " : '') . "$n)",
            default => throw new \LogicException('Not a function of circles: ' . $fn->value),
        };
    }

    /** PostgreSQL's own polygon, path, lseg or box as a figure of the standard: of the column itself an index serves. */
    private static function figure(string $own, SqlType $type): string
    {
        $as = "CAST($own AS geometry)";

        return match ($type) {
            // PostGIS drops that a path is closed: its first point is made its last
            SqlType::Path => "CASE WHEN isclosed($own) THEN ST_AddPoint($as, ST_StartPoint($as)) ELSE $as END",
            // from its lower left corner counterclockwise, as in MySQL
            SqlType::Box => "ST_Reverse(CAST(CAST($own AS polygon) AS geometry))",
            SqlType::Segment => "ST_MakeLine(CAST(($own)[0] AS geometry), CAST(($own)[1] AS geometry))",
            default => $as,
        };
    }

    /** A function of points of a plane, by PostgreSQL's own point, as the standard says it (docs/geometry.md). */
    private static function pointCall(Func $fn, string $a, string $b, string $distance): string
    {
        [$p, $q] = [self::own($a, 'point'), self::own($b, 'point')];
        $of = static fn (string $value): string => "CASE WHEN $a IS NOT NULL THEN $value END";

        return match ($fn) {
            Func::GeoDistance => "($p <-> $q)",
            // the circle is for a GiST index of the column, a hair wider (its tolerance); the distance decides
            Func::GeoWithinDistance => "($p <@ circle($q, CAST($distance AS double precision)) AND ($p <-> $q) <= $distance)",
            Func::GeoContains, Func::GeoIntersects => "(($p)[0] = ($q)[0] AND ($p)[1] = ($q)[1])",
            Func::GeoX => "($p)[0]",
            Func::GeoY => "($p)[1]",
            Func::GeoArea, Func::GeoLength => $of('CAST(0 AS double precision)'),
            Func::GeoSrid => $of('0'),
            Func::GeoSphereDistance => throw new PlacementException(PlacementError::FeatureNotSupported, 'sphereDistance() is on the Earth: SRID 4326 (docs/geometry.md).'),
            default => throw new \LogicException('Not a function of figures: ' . $fn->value),
        };
    }

    /** Of what the functions use (docs/geometry.md): on the Earth the column's geography, a solid polygon's figure. */
    public function spatialIndex(string $name, string $table, string $column, bool $nullable, ColumnType $type): string
    {
        $of = $this->quote($column);
        $of = match (true) {
            $type->kind === TypeKind::Line => throw new PlacementException(PlacementError::FeatureNotSupported, 'PostgreSQL has no index of endless lines (docs/geometry.md).'),
            $type->kind === TypeKind::Circle => $of,
            $type->sqlType()->isPlaneFigure() => '(' . self::figure($of, $type->sqlType()) . ')',
            $type->srid === 4326 => "(CAST($of AS geography))",
            default => $of,
        };

        return 'CREATE INDEX ' . $this->quote($name) . ' ON ' . $table . " USING gist ($of)";
    }

    public function vectorIndex(string $name, string $table, string $column): string
    {
        return 'CREATE INDEX ' . $this->quote($name) . ' ON ' . $table . ' USING gin (' . $this->quote($column) . ')';
    }

    public function generatedClause(ColumnType $type): ?string
    {
        if ($type->kind !== TypeKind::TextVector) {
            return null;
        }

        return match (true) {
            $type->sources !== [] => 'GENERATED ALWAYS AS (' . self::tsVector(array_map($this->quote(...), $type->sources), (string) $type->language) . ') STORED',
            $type->generated !== null => 'GENERATED ALWAYS AS (' . $type->generated . ') STORED',
            default => null,
        };
    }

    /** @return non-empty-list<string> */
    public function fulltextIndex(string $name, string $table, array $columns, string $language): array
    {
        $vector = self::tsVector(array_map($this->quote(...), $columns), $language);

        return ['CREATE INDEX ' . $this->quote($name) . ' ON ' . $table . ' USING gin (' . $vector . ')'];
    }

    /** citext for a case-insensitive string (the extension must be there); accents have no such type. */
    private function stringType(ColumnType $type): string
    {
        if ($type->accentInsensitive) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'A string without regard to accents: PostgreSQL has no such type.');
        }

        return match (true) {
            $type->caseInsensitive => 'citext',
            $type->length === null => 'text', // a limit in bytes is a CHECK
            $type->fixed => sprintf('char(%d)', $type->length),
            default => sprintf('varchar(%d)', $type->length),
        };
    }

    public function readColumn(ColumnType $type, string $sql): string
    {
        // a type of the database's own as its kind: a string its text, oid a number
        if (self::native($type)) {
            return $type->kind === TypeKind::Integer ? "CAST($sql AS bigint)" : "CAST($sql AS text)";
        }

        return match ($type->kind) {
            TypeKind::Bits => "CAST($sql AS bigint)",
            // geography read as the geometry of queries (docs/geometry.md)
            TypeKind::Point, TypeKind::SolidPolygon, TypeKind::Path, TypeKind::Segment, TypeKind::Box, TypeKind::Circle, TypeKind::Line => "CAST($sql AS text)",
            TypeKind::Geometry => $type->geography ? "CAST($sql AS geometry)" : $sql,
            TypeKind::Money => "CAST($sql AS numeric)", // money's own text depends on the server's locale
            // an interval is a number in queries, as in MySQL: months, microseconds
            TypeKind::Months => "CAST(EXTRACT(YEAR FROM $sql) * 12 + EXTRACT(MONTH FROM $sql) AS integer)",
            TypeKind::Duration => "CAST(EXTRACT(EPOCH FROM $sql) * 1000000 AS bigint)",
            // months · 10²⁰ + microseconds; a day of its own (from elsewhere) is 24 hours, as ours
            TypeKind::Interval => "(CAST(EXTRACT(YEAR FROM $sql) * 12 + EXTRACT(MONTH FROM $sql) AS numeric) * " . self::SHIFT
                . " + ROUND((EXTRACT(EPOCH FROM $sql) - (EXTRACT(YEAR FROM $sql) * 12 + EXTRACT(MONTH FROM $sql)) * 2592000) * 1000000))",
            // a cidr as the inet of queries: one type meets the other
            TypeKind::Cidr => "CAST($sql AS inet)",
            // an enum as text, as MySQL compares one: = 'other' is false, not an error
            TypeKind::Enum => self::nativeEnum($type) ? "CAST($sql AS text)" : $sql,
            // the array as the bits of its values: the first 1, the second 2 (docs/set.md)
            TypeKind::Set => "(SELECT CASE WHEN sv.s IS NULL THEN NULL ELSE COALESCE((SELECT bit_or(CAST(1 AS bigint) << (array_position("
                . self::textArray($type->values) . ', CAST(u.v AS text)) - 1)) FROM unnest(sv.s) AS u(v)), 0) END FROM (SELECT ' . $sql . ' AS s) AS sv)',
            // int4range as the int8range of queries
            TypeKind::Range => PostgresRanges::columnType($type->element ?? throw new \LogicException('A range without ends.')) === 'int4range'
                ? PostgresRanges::retyped($sql, 'int8range', 'bigint', 'int4range') : $sql,
            TypeKind::MultiRange => PostgresRanges::columnType($type->element ?? throw new \LogicException('A range without ends.'), true) === 'int4multirange'
                ? PostgresRanges::retypedMulti($sql, 'int8multirange', 'int8range', 'bigint', 'int4multirange') : $sql,
            // uuid[] is text[] in queries, as a uuid is a string: compared and joined with strings
            TypeKind::Array => match ($type->element?->kind) {
                // enum[] as text[]: compared as text, as an enum (docs/ddl.md, Т1)
                TypeKind::Uuid, TypeKind::Enum => "CAST($sql AS text[])",
                // a time of day as text: 03:04:05, with six digits when it keeps them — as MySQL's
                TypeKind::Time => PostgresArrays::timeText($sql, (int) $type->element->fraction),
                // an interval[] as the numbers of queries, element by element
                TypeKind::Months, TypeKind::Duration, TypeKind::Interval => "(SELECT CASE WHEN q.a IS NOT NULL THEN ARRAY(SELECT " . $this->readColumn($type->element, 'u.e')
                    . " FROM unnest(q.a) WITH ORDINALITY AS u(e, n) ORDER BY u.n) END FROM (SELECT $sql AS a) AS q)",
                default => $sql,
            },
            default => $sql,
        };
    }

    public function writeColumn(ColumnType $type, string $sql): string
    {
        if (self::native($type)) {
            return "CAST($sql AS {$type->raw})";
        }

        return match ($type->kind) {
            TypeKind::Bits => sprintf('CAST(CAST(%s AS bigint) AS bit(%d))', $sql, $type->length),
            TypeKind::Point, TypeKind::SolidPolygon, TypeKind::Path, TypeKind::Segment, TypeKind::Box, TypeKind::Circle, TypeKind::Line => self::own($sql, $type->sqlType()->value),
            TypeKind::Geometry => $type->geography ? "CAST($sql AS geography)" : $sql,
            TypeKind::Money => "CAST(CAST($sql AS numeric) AS money)",
            TypeKind::Months => "(CAST($sql AS integer) * INTERVAL '1 month')",
            TypeKind::Duration => "(CAST($sql AS bigint) * INTERVAL '1 microsecond')",
            TypeKind::Interval => '(' . self::intervalMonths($sql) . " * INTERVAL '1 month' + " . self::intervalTime($sql) . " * INTERVAL '1 microsecond')",
            TypeKind::Range => PostgresRanges::columnType($type->element ?? throw new \LogicException('A range without ends.')) === 'int4range'
                ? PostgresRanges::retyped($sql, 'int4range', 'integer', 'int8range') : $sql,
            // through text, as a cidr is read: an address with bits past its mask fails (inet to cidr would drop them)
            TypeKind::Cidr => "CAST(CAST($sql AS text) AS cidr)",
            // text is not assigned to an enum: cast
            TypeKind::Enum => self::nativeEnum($type) ? "CAST(CAST($sql AS text) AS " . $this->enumType($type) . ')' : $sql,
            // the bits as the array of their values, in the list's order
            TypeKind::Set => '(SELECT CASE WHEN sw.m IS NULL THEN NULL ELSE CAST(ARRAY(SELECT u.v FROM unnest(' . self::textArray($type->values)
                . ') WITH ORDINALITY AS u(v, i) WHERE (sw.m & (CAST(1 AS bigint) << CAST(u.i - 1 AS integer))) <> 0 ORDER BY u.i) AS ' . $this->enumType($type)
                . '[]) END FROM (SELECT CAST(' . $sql . ' AS bigint) AS m) AS sw)',
            TypeKind::MultiRange => PostgresRanges::columnType($type->element ?? throw new \LogicException('A range without ends.'), true) === 'int4multirange'
                ? PostgresRanges::retypedMulti($sql, 'int4multirange', 'int4range', 'integer', 'int8multirange') : $sql,
            TypeKind::Array => match ($type->element?->kind) {
                TypeKind::Uuid => "CAST($sql AS uuid[])",
                TypeKind::Enum => "CAST(CAST($sql AS text[]) AS " . $this->enumType($type->element) . '[])',
                TypeKind::Time => sprintf('CAST(%s AS time(%d)[])', $sql, $type->element->fraction),
                TypeKind::Months, TypeKind::Duration, TypeKind::Interval => "(SELECT CASE WHEN q.a IS NOT NULL THEN ARRAY(SELECT " . $this->writeColumn($type->element, 'u.e')
                    . ' FROM unnest(q.a) WITH ORDINALITY AS u(e, n) ORDER BY u.n) END FROM (SELECT CAST(' . $sql . ' AS ' . PostgresArrays::element($type->element->sqlType()) . '[]) AS a) AS q)',
                default => $sql,
            },
            default => $sql,
        };
    }

    /** An enum sorts in its list's order: the position in the list. */
    public function enumSort(string $value, array $values): string
    {
        return sprintf('array_position(ARRAY[%s]::text[], (%s)::text)', implode(', ', array_map($this->literal(...), $values)), $value);
    }

    public function typeCheck(ColumnType $type, string $column): ?string
    {
        return match (true) {
            // a type of the database's own keeps itself
            self::native($type) => null,
            $type->kind === TypeKind::Integer && !in_array([$type->bytes, $type->unsigned], [[2, false], [4, false], [8, false]], true)
                => sprintf('%s BETWEEN %s AND %s', $column, ...$type->range()),
            $type->kind === TypeKind::String && $type->bytes !== null => sprintf('octet_length(%s) <= %d', $column, $type->bytes),
            $type->kind === TypeKind::String && $type->caseInsensitive && $type->length !== null
                => sprintf('char_length(%s) %s %d', $column, $type->fixed ? '=' : '<=', $type->length),
            $type->kind === TypeKind::Year => sprintf('%1$s = 0 OR %1$s BETWEEN 1901 AND 2155', $column),
            $type->kind === TypeKind::Geometry && !$type->geography => implode(' AND ', array_filter([
                $type->dimension === Dimension::Any && $type->shape !== null ? sprintf("ST_GeometryType(%s) = 'ST_%s'", $column, $type->shape) : '',
                $type->srid === 0 || $type->dimension === Dimension::Any && $type->srid !== null ? sprintf('ST_SRID(%s) = %d', $column, $type->srid) : '',
                $type->dimension === Dimension::XY && $type->shape === null && $type->srid === null ? sprintf('ST_CoordDim(%s) = 2', $column) : '',
                // on the Earth: longitude and latitude within their bounds, as MySQL keeps them (docs/geometry.md)
                $type->srid === 4326 ? sprintf('ST_XMin(%1$s) >= -180 AND ST_XMax(%1$s) <= 180 AND ST_YMin(%1$s) >= -90 AND ST_YMax(%1$s) <= 90', $column) : '',
            ])) ?: null,
            // one dimension (a matrix is another type); the most elements — and so it is known as ours
            $type->kind === TypeKind::Array && $type->matrix
                => sprintf('array_ndims(%1$s) = 2', $column) . ($type->length === null ? '' : sprintf(' AND array_length(%s, 1) <= %d', $column, $type->length)),
            $type->kind === TypeKind::Array && $type->element?->kind === TypeKind::Array => PostgresArrays::jsonCheck($column, $type),
            $type->kind === TypeKind::Array => sprintf('array_ndims(%1$s) <= 1', $column) . ($type->length === null ? '' : sprintf(' AND cardinality(%s) <= %d', $column, $type->length)),
            $type->kind === TypeKind::Enum && self::nativeEnum($type) => null,
            $type->kind === TypeKind::Enum => sprintf('%s IN (%s)', $column, implode(', ', array_map($this->literal(...), $type->values))),
            $type->kind === TypeKind::Bytes && $type->length !== null
                => sprintf('octet_length(%s) %s %d', $column, $type->fixed ? '=' : '<=', $type->length),
            default => null,
        };
    }

    public function identityClause(): string
    {
        return 'GENERATED BY DEFAULT AS IDENTITY';
    }

    public function defaultClause(string $value, bool $isLiteral, bool $isNow, ColumnType $type): string
    {
        return 'DEFAULT ' . ($isLiteral || $isNow ? ($isNow ? 'CURRENT_TIMESTAMP' : $value) : '(' . $value . ')');
    }

    public function checkKeyType(ColumnType $type, string $column): void
    {
    }

    public function supports(DdlFeature $feature): bool
    {
        return $feature !== DdlFeature::ReplaceMaterializedView && $feature !== DdlFeature::RenameWithOtherChanges;
    }

    public function truncate(string $table, bool $restartIdentity, bool $cascade): string
    {
        return 'TRUNCATE TABLE ' . $table . ($restartIdentity ? ' RESTART IDENTITY' : ' CONTINUE IDENTITY') . ($cascade ? ' CASCADE' : '');
    }

    public function dropIndex(string $index, string $table, ?string $schema, bool $ifExists): string
    {
        return 'DROP INDEX ' . ($ifExists ? 'IF EXISTS ' : '') . ($schema === null ? '' : $this->quote($schema) . '.') . $this->quote($index);
    }

    public function dropConstraint(Constraint|string $constraint, string $table): string
    {
        return 'DROP CONSTRAINT ' . $this->quote(is_string($constraint) ? $constraint : $constraint->nameIn($table));
    }

    public function generatedValue(ColumnType $type, string $sql): string
    {
        if ($type->kind !== TypeKind::Enum || !self::nativeEnum($type)) {
            return $this->writeColumn($type, $sql);
        }

        // PostgreSQL counts text::enum as one that may change, and takes none such here: the values are written out
        $enum = $this->enumType($type);
        $values = implode(' ', array_map(fn (string $v): string => 'WHEN ' . $this->literal($v) . ' THEN CAST(' . $this->literal($v) . " AS $enum)", $type->values));

        return "CASE CAST($sql AS text) $values ELSE CASE WHEN CAST(CAST($sql AS text) || ' is no value of the enum' AS integer) IS NULL THEN CAST(NULL AS $enum) END END";
    }

    public function generatedColumn(string $expression, bool $stored): string
    {
        return $stored || $this->atLeast('18')
            ? "GENERATED ALWAYS AS ($expression) " . ($stored ? 'STORED' : 'VIRTUAL')
            : throw new PlacementException(PlacementError::FeatureNotSupported, 'PostgreSQL computes a column when read from version 18 on: before it only stored: true (docs/ddl.md).');
    }

    public function alterColumn(string $column, string $definition, string $type, bool $nullable, ?string $default, ?string $generated, ?string $was): array
    {
        $of = 'ALTER COLUMN ' . $column;

        return [
            "$of TYPE $type",
            "$of " . ($nullable ? 'DROP NOT NULL' : 'SET NOT NULL'),
            ...match (true) {
                $generated !== null && $generated === $was => [],
                $generated !== null => $was !== null && $this->atLeast('17') && substr($generated, -7) === substr($was, -7)
                    ? ["$of SET EXPRESSION AS " . substr($generated, strlen('GENERATED ALWAYS AS '), -7)]
                    : throw new PlacementException(PlacementError::FeatureNotSupported, 'PostgreSQL makes no plain column generated, and changes an expression from version 17 on: drop the column and add it anew (docs/ddl.md).'),
                $was !== null => ["$of DROP EXPRESSION", ...($default === null ? [] : ["$of SET $default"])],
                default => ["$of " . ($default === null ? 'DROP DEFAULT' : 'SET ' . $default)],
            },
        ];
    }

    public function renameTo(string $name, ?string $schema): string
    {
        return $this->quote($name);
    }

    public function nullSafeEquals(string $left, string $right): string
    {
        return "$left IS NOT DISTINCT FROM $right";
    }

    public function withMaterialized(bool $once): string
    {
        return $once ? ' MATERIALIZED' : ' NOT MATERIALIZED';
    }

    public function random(): string
    {
        return 'random()';
    }

    public function call(Func $fn, ?string $option, array $args, array $types): string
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
            return $this->geo($fn, $option, $args);
        }

        if (str_starts_with($fn->value, 'circle_') || $fn === Func::LineDistance) {
            return self::roundCall($fn, $option, $args);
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
            Func::JsonGet => '(' . $a . implode('', array_map(
                static fn (string $step, SqlType $type): string => ' -> CAST(' . $step . ($type === SqlType::Integer ? ' AS integer)' : ' AS text)'),
                array_slice($args, 1),
                array_slice($types, 1),
            )) . ')',
            Func::JsonNumber => "CAST($a AS numeric)",
            Func::JsonBool => "CAST($a AS boolean)",
            Func::JsonValue => $this->jsonValue($a, array_slice($args, 1), array_slice($types, 1), self::jsonOption($option)),
            Func::JsonExists => $this->jsonExists($a, array_slice($args, 1), array_slice($types, 1), self::jsonOption($option)),
            Func::JsonQuery => $this->jsonQuery($a, array_slice($args, 1), array_slice($types, 1), self::jsonOption($option)),
            Func::IsJson => "$a IS JSON " . strtoupper((string) $option),
            Func::JsonKind => "jsonb_typeof($a)",
            // round(double, n) does not exist: by numeric, which rounds halves away from zero as MySQL's DECIMAL does
            Func::Round => count($args) === 1 ? "ROUND($a)" : "ROUND(CAST($a AS numeric), $b)",
            Func::IsNotTrue => "($a) IS NOT TRUE",
            Func::Same => '(' . $this->nullSafeEquals($a, $b) . ')',
            Func::Ilike => "($a ILIKE $b)",
            // the option is 'i' or 'c' (case), for a replacement followed by the replacement in our $1 syntax
            Func::RegexMatch => '(' . $a . ($option === 'i' ? ' ~* ' : ' ~ ') . $b . ')',
            Func::RegexReplace => "REGEXP_REPLACE($a, $b, " . $this->literal(self::replacement(substr((string) $option, 1))) . ", '" . (str_starts_with((string) $option, 'i') ? 'gi' : 'g') . "')",
            // a figure from its WKB, x before y (docs/geometry.md)
            Func::PointValue => "CAST(point(CAST($a AS double precision), CAST($b AS double precision)) AS text)",
            // x y,x y,… as ((x,y),(x,y),…)
            Func::PlaneValue => self::planeValue($a, (string) $option),
            Func::PlaneToGeometry => self::figure(self::own($a, (string) $option), SqlType::from((string) $option)),
            Func::PathIsClosed => 'isclosed(' . self::own($a, 'path') . ')',
            Func::PointToGeometry => 'CAST(' . self::own($a, 'point') . ' AS geometry)',
            // point has no SRID, no height, no POINT EMPTY (PostGIS would drop them silently): refused, as MySQL's POINT SRID 0
            // does; what is no point PostGIS refuses
            Func::GeometryToPoint => "CAST(CASE WHEN ST_SRID($a) <> 0 OR ST_IsEmpty($a) OR ST_CoordDim($a) <> 2 THEN CAST(CAST('not a point of a plane: ' || ST_AsEWKT($a) AS integer) AS text)"
                . " ELSE CAST(CAST($a AS point) AS text) END AS text)",
            Func::GeometryValue => "ST_GeomFromWKB(decode($a, 'hex'), CAST($b AS integer))",
            // SUBSTRING … FROM gives the first group: the whole pattern is made that group
            Func::RegexSubstr => "SUBSTRING($a FROM " . ($option === 'i' ? "'(?i)(' || " : "'(' || ") . "$b || ')')",
            Func::Cast => $this->cast($a, $types[0] ?? null, (string) $option),
            Func::CurrentDate => 'CURRENT_DATE',
            Func::Position => "POSITION($a IN $b)",
            // SUBSTRING(text, ?, ?) with untyped parameters is the regular-expression form: FROM … FOR … is not
            Func::Substring => "SUBSTRING($a FROM CAST($b AS integer)" . (isset($args[2]) ? ' FOR CAST(' . $args[2] . ' AS integer)' : '') . ')',
            Func::DateTrunc => "DATE_TRUNC('" . $option . "', $a)",
            Func::AddInterval => $option === 'interval' ? self::addMixed($a, $b) : self::addInterval($a, $b, (string) $option),
            Func::IntervalOf => $option === 'months' ? "(CAST($a AS numeric) * " . self::SHIFT . ')' : "CAST($a AS numeric)",
            Func::IntervalMonths => self::intervalMonths($a),
            Func::IntervalTime => self::intervalTime($a),
            Func::IntervalCompare => IntervalOrder::compare((string) $option, $a, $b, 'numeric', self::monthDays(...)),
            Func::Whole => "CASE WHEN CAST($a AS numeric) = TRUNC(CAST($a AS numeric)) THEN CAST($a AS bigint) ELSE CAST('not a whole number of months: ' || CAST($a AS text) AS bigint) END",
            Func::Diff => match ($option) {
                'month', 'quarter', 'year' => WholeMonths::diff(self::months($b, $a), (string) $option, '/'),
                'microsecond' => "CAST(EXTRACT(EPOCH FROM ($a - $b)) * 1000000 AS bigint)",
                'interval' => IntervalOrder::period($b, $a, self::months(...), static fn (string $later, string $earlier, string $months): string
                    => "CAST(EXTRACT(EPOCH FROM ($later - ($earlier + $months * INTERVAL '1 month'))) * 1000000 AS bigint)", 'numeric'),
                default => "CAST(TRUNC(EXTRACT(EPOCH FROM ($a - $b)) / " . ['second' => 1, 'minute' => 60, 'hour' => 3600, 'day' => 86400, 'week' => 604800][$option ?? 'second'] . ') AS bigint)',
            },
            Func::DayOfWeek => "CAST(EXTRACT(ISODOW FROM $a) AS integer)",
            default => strtoupper($fn->value) . '(' . implode(', ', $args) . ')',
        };
    }

    public function stringAgg(string $value, string $separator, array $order, ?string $filter): string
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

    public function arrayAgg(string $value, array $order, \EugeneErg\Preparer\Expression\ArrayOf $of, ?string $filter): string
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

    public function boolAggregate(bool $and): string
    {
        return $and ? 'BOOL_AND' : 'BOOL_OR';
    }

    public function longConcatHint(): string
    {
        return '';
    }

    public function orderItem(Writing\SortKey $key): string
    {
        // PostgreSQL's own: NULL greater than any value; NULLS … only where that is not what is asked
        $own = $key->descending ? Nulls::First : Nulls::Last;

        return $key . ($key->descending ? ' DESC' : '') . ($key->nulls === $own || !$key->nullable ? '' : ' NULLS ' . strtoupper($key->nulls->value));
    }

    public function rangeSort(string $range, \EugeneErg\Preparer\Expression\RangeOf $of): string
    {
        return $range;
    }

    /** @param list<string> $values */
    private static function textArray(array $values): string
    {
        return 'CAST(ARRAY[' . implode(', ', array_map(static fn (string $v): string => "'" . str_replace("'", "''", $v) . "'", $values)) . '] AS text[])';
    }

    public function enumPositions(string $array, array $values): string
    {
        return '(SELECT CASE WHEN q.a IS NOT NULL THEN ARRAY(SELECT CAST(array_position(' . self::textArray($values) . ', u.e) AS bigint)'
            . " FROM unnest(q.a) WITH ORDINALITY AS u(e, n) ORDER BY u.n) END FROM (SELECT CAST($array AS text[]) AS a) AS q)";
    }

    public function setSort(string $set): string
    {
        // the sign bit turned over: a bigint sorts as an unsigned number
        return "($set # CAST(-9223372036854775808 AS bigint))";
    }

    /** Whether a column is of a type of PostgreSQL's own kept by its name: an integer or a string read so. */
    private static function native(ColumnType $type): bool
    {
        return $type->raw !== null && in_array($type->kind, [TypeKind::Integer, TypeKind::String], true);
    }

    /** Whether an enum is PostgreSQL's own type: not one of case insensitive values (citext and a CHECK). */
    private static function nativeEnum(ColumnType $type): bool
    {
        return $type->kind === TypeKind::Enum && !$type->caseInsensitive;
    }

    private function enumType(ColumnType $type): string
    {
        $name = $type->raw ?? throw new \LogicException('An enum of no type name: a column of a table names it (docs/ddl.md, Т1).');

        return ($type->typeSchema === null ? '' : $this->quote($type->typeSchema) . '.') . $this->quote($name);
    }

    /**
     * The types a column needs made before it and dropped after it: an enum's (docs/ddl.md, Т1).
     *
     * @return array{create: list<string>, drop: list<string>}
     */
    public function columnTypes(ColumnType $type): array
    {
        // an array of enums: its elements' type
        if ($type->kind === TypeKind::Array && $type->element !== null && $type->element->kind === TypeKind::Enum) {
            return $this->columnTypes($type->element);
        }

        if (!self::nativeEnum($type) && $type->kind !== TypeKind::Set) {
            return ['create' => [], 'drop' => []];
        }

        $name = $this->enumType($type);

        return [
            // the enum of a set is marked so: an array of an enum is a set only by it (docs/set.md)
            'create' => ["CREATE TYPE $name AS ENUM (" . implode(', ', array_map($this->literal(...), $type->values)) . ')',
                ...($type->kind === TypeKind::Set ? ["COMMENT ON TYPE $name IS 'set'"] : [])],
            'drop' => ["DROP TYPE IF EXISTS $name"],
        ];
    }

    /**
     * A column's enum of other values: a new type, the column moved to it by its text (a value no longer
     * there fails), the old type dropped, the new one named as it.
     *
     * @return list<string> statements around ALTER TABLE: before it, its clause, after it
     */
    public function retypeEnum(string $table, string $column, ColumnType $type): array
    {
        // a set, an array of enums: arrays of them
        $array = $type->kind === TypeKind::Set || $type->kind === TypeKind::Array ? '[]' : '';
        $type = $type->kind === TypeKind::Array ? ($type->element ?? throw new \LogicException('An array without elements.')) : $type;
        $name = $type->raw ?? throw new \LogicException('An enum of no type name.');
        $new = $type->named($name . '_new', $type->typeSchema);

        return [
            ...$this->columnTypes($new)['create'],
            "ALTER TABLE $table ALTER COLUMN $column TYPE " . $this->enumType($new) . "$array USING CAST(CAST($column AS text$array) AS " . $this->enumType($new) . "$array)",
            "DROP TYPE IF EXISTS {$this->enumType($type)}",
            'ALTER TYPE ' . $this->enumType($new) . ' RENAME TO ' . $this->quote($name),
        ];
    }

    public function inetSort(string $inet): string
    {
        return $inet;
    }

    public function rangeAgg(string $value, \EugeneErg\Preparer\Expression\RangeOf $of, ?string $filter): string
    {
        return self::filtered('range_agg(' . $value . ')', $filter);
    }

    public function unnestRanges(string $multirange, string $alias, string $value, string $ordinality): string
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

        // PostgreSQL casts only integers to boolean
        if ($to === SqlType::Boolean && in_array($from, [SqlType::Integer, SqlType::Numeric, SqlType::Float], true)) {
            return "($a <> 0)";
        }

        // whatever the column is, its text tells: 5, 0.5, true, 'yes'
        if ($to === SqlType::Boolean && $from === SqlType::Unknown) {
            $word = "LOWER(BTRIM(CAST($a AS text)))";

            return "CASE WHEN $word IN (" . self::TRUE_WORDS . ") THEN TRUE WHEN $word IN (" . self::FALSE_WORDS . ") THEN FALSE"
                . " WHEN $word ~ '" . self::JSON_NUMBER . "' THEN CAST($word AS numeric) <> 0 ELSE CAST($word AS boolean) END";
        }

        $type = match (true) {
            $detail === '' => $this->castType($to),
            $to === SqlType::Integer => ['2' => 'smallint', '8' => 'bigint'][rtrim($detail, '!')] ?? 'integer',
            $to === SqlType::Numeric => "numeric($detail)",
            $to === SqlType::Float => 'real',
            $to === SqlType::String => "varchar($detail)",
            $detail === 'date' => 'date',
            default => "timestamp($detail)",
        };

        // a text with an offset would lose it silently, 'Jan 2' and 'now' are PostgreSQL's own
        if ($from === SqlType::String && $to === SqlType::DateTime) {
            return "CASE WHEN CAST($a AS text) ~ '" . self::DATE_TEXT . "' THEN CAST(CAST($a AS text) AS $type) ELSE CAST('not a date: ' || CAST($a AS text) AS $type) END";
        }

        return "CAST($a AS $type)";
    }

    public function moment(string $sql): string
    {
        return "CAST($sql AS timestamptz)";
    }

    public function select(): Writing\SelectWriter
    {
        return new Writing\PostgresSelect($this);
    }

    public function modify(): Writing\ModifyWriter
    {
        return new Writing\PostgresModify();
    }

    public function rowOrder(\EugeneErg\Preparer\Expression\Function\RowOrder $order, bool $volatile): \EugeneErg\Preparer\Expression\Expression
    {
        return $order; // an index on (a, b) reads it
    }

    public function fraction(string $sql, int|float|string|null $value, bool $known): string
    {
        return $known ? $sql : $this->constant($sql, SqlType::Numeric, $value);
    }

    public function aggregate(string $function, ?string $value, bool $distinct, ?string $filter): string
    {
        return self::filtered($function . '(' . ($value === null ? '*' : ($distinct ? 'DISTINCT ' : '') . $value) . ')', $filter);
    }

    private static function filtered(string $aggregate, ?string $filter): string
    {
        return $filter === null ? $aggregate : $aggregate . ' FILTER (WHERE ' . $filter . ')';
    }

    public function constant(string $sql, SqlType $type, int|float|string|null $value): string
    {
        // bigint: 3000000000 is a constant too
        return 'CAST(' . $sql . ' AS ' . ($type === SqlType::Integer ? 'bigint' : 'numeric') . ')';
    }

    public function typedValue(string $sql, SqlType $type): string
    {
        return $type === SqlType::DateTime ? "CAST($sql AS timestamp)" : $sql;
    }

    private const SHIFT = '100000000000000000000';

    /** The months of a mixed interval's number. */
    public static function intervalMonths(string $code): string
    {
        return "CAST(ROUND(CAST($code AS numeric) / " . self::SHIFT . ') AS integer)';
    }

    /** The microseconds of a mixed interval's number. */
    public static function intervalTime(string $code): string
    {
        return "CAST(CAST($code AS numeric) - ROUND(CAST($code AS numeric) / " . self::SHIFT . ') * ' . self::SHIFT . ' AS bigint)';
    }

    /** date + (months, time): months first going forward, time first going back — so it can be taken back (docs/intervals.md). */
    private static function addMixed(string $date, string $code): string
    {
        $time = static fn (string $d): string => "($d + iv.s * INTERVAL '1 microsecond')";

        return '(SELECT CASE WHEN iv.m >= 0 THEN ' . $time(self::addInterval($date, 'iv.m', 'month'))
            . ' ELSE ' . self::addInterval($time($date), 'iv.m', 'month') . ' END'
            . ' FROM (SELECT ' . self::intervalMonths($code) . ' AS m, ' . self::intervalTime($code) . ' AS s) AS iv)';
    }

    /** Days from $start to $months months after it ($months below 4800): a date written in the text. */
    public static function monthDays(string $start, string $months): string
    {
        return "(CAST(DATE '$start' + CAST($months AS integer) * INTERVAL '1 month' AS date) - DATE '$start')";
    }

    /** Whole months from $from to $to, the day kept (WholeMonths): an integer. */
    public static function months(string $from, string $to): string
    {
        return WholeMonths::months(
            $from,
            $to,
            static fn (string $a, string $b): string => "CAST((EXTRACT(YEAR FROM $b) * 12 + EXTRACT(MONTH FROM $b)) - (EXTRACT(YEAR FROM $a) * 12 + EXTRACT(MONTH FROM $a)) AS integer)",
            static fn (string $d): string => "($d - DATE_TRUNC('month', $d))",
            static fn (string $d): string => "EXTRACT(DAY FROM $d)",
            static fn (string $d, string $n): string => "($d + $n * INTERVAL '1 month')",
        );
    }

    /**
     * A date later by a number of units. Months keep the day, as the standard does: a day the month lacks
     * (January 31 + 1 month) fails instead of moving, so taking the months away again gives the date back.
     */
    private static function addInterval(string $date, string $amount, string $unit): string
    {
        $result = "($date + $amount * INTERVAL '" . match ($unit) {
            'quarter' => '3 month',
            default => '1 ' . $unit,
        } . "')";

        if (!in_array($unit, ['month', 'quarter', 'year'], true)) {
            return $result;
        }

        return "CASE WHEN EXTRACT(DAY FROM $result) = EXTRACT(DAY FROM $date) THEN $result"
            . " ELSE CAST('no such date: ' || to_char($date, 'YYYY-MM-DD') || ' + ' || CAST($amount AS text) || ' $unit' AS timestamp) END";
    }

    /**
     * The items the path finds, as a jsonb array: jsonpath of PostgreSQL is the standard's. Steps come as
     * parameters, so the path is put together in SQL; silent — errors of a strict path give no items.
     *
     * @param list<string> $steps
     * @param list<SqlType> $types
     */
    private static function jsonItems(string $json, array $steps, array $types, bool $strict, bool $silent): string
    {
        $path = "'" . ($strict ? 'strict' : 'lax') . " \$'" . implode('', array_map(
            static fn (string $step, SqlType $type): string => $type === SqlType::Integer
                ? " || '[' || CAST($step AS integer) || ']'"
                : " || '.' || CAST(to_json(CAST($step AS text)) AS text)",
            $steps,
            $types,
        ));

        return "jsonb_path_query_array($json, CAST($path AS jsonpath)" . ($silent ? ", '{}', true)" : ')');
    }

    /**
     * JSON_QUERY: the items of the path, one or wrapped (JsonWrapper); none — NULL.
     *
     * @param list<string> $steps
     * @param list<SqlType> $types
     * @param array{strict: bool, wrapper?: string, null?: bool} $option
     */
    private function jsonQuery(string $json, array $steps, array $types, array $option): string
    {
        $null = (bool) ($option['null'] ?? false);
        $items = 'json.items';
        $count = "jsonb_array_length($items)";
        $item = "($items -> 0)";

        return "(SELECT CASE WHEN $count IS NULL OR $count = 0 THEN NULL " . match ($option['wrapper'] ?? 'without') {
            'unconditional' => "ELSE $items",
            'conditional' => "WHEN $count = 1 AND jsonb_typeof($item) IN ('object', 'array') THEN $item ELSE $items",
            default => "WHEN $count > 1 THEN " . ($null ? 'NULL' : "to_jsonb(CAST('JSON_QUERY: ' || $count || ' items, one expected: a wrapper puts them in an array' AS numeric))") . " ELSE $item",
        } . ' END FROM (SELECT ' . self::jsonItems($json, $steps, $types, $option['strict'], $null) . ' AS items) AS json)';
    }

    /**
     * JSON_VALUE: one scalar, converted as the standard casts it; anything else fails, or is NULL ON ERROR.
     * A subquery reads the items once; each reason to fail reads the value, so it is not folded ahead of its WHEN.
     *
     * @param list<string> $steps
     * @param list<SqlType> $types
     * @param array{strict: bool, type?: string, null?: bool} $option
     */
    private function jsonValue(string $json, array $steps, array $types, array $option): string
    {
        $type = SqlType::from((string) ($option['type'] ?? 'string'));
        $null = (bool) ($option['null'] ?? false);
        $items = 'json.items'; // computed once, in the subquery below
        $item = "($items -> 0)";
        $kind = "jsonb_typeof($items -> 0)";
        $text = "($items ->> 0)";
        $count = "jsonb_array_length($items)";
        $fail = static fn (string $reason): string => $null ? 'NULL' : match ($type) {
            SqlType::Boolean => "CAST($reason AS boolean)",
            SqlType::String => "CAST(CAST($reason AS numeric) AS text)",
            default => "CAST($reason AS numeric)",
        };
        $number = "CASE $kind WHEN 'number' THEN ROUND(CAST($item AS numeric), 30)"
            . " WHEN 'string' THEN CASE WHEN $text ~ '" . self::JSON_NUMBER . "' THEN ROUND(CAST($text AS numeric), 30) END END";
        $numeric = "CASE WHEN ABS($number) < 1e35 THEN $number ELSE " . $fail("'JSON_VALUE: not a number in range: a ' || $kind") . ' END';
        $scalar = match ($type) {
            SqlType::Integer => "CAST(ROUND($numeric) AS bigint)",
            SqlType::Float => "CAST($numeric AS double precision)",
            SqlType::Numeric => $numeric,
            SqlType::String => "CASE WHEN $kind <> 'number' THEN $text WHEN ABS(CAST($item AS numeric)) < 1e35 THEN "
                . self::trimmed("CAST(ROUND(CAST($item AS numeric), 30) AS text)") . ' ELSE ' . $fail("'JSON_VALUE: not a number in range: a ' || $kind") . ' END',
            default => "CASE WHEN $kind = 'boolean' THEN CAST($item AS boolean) WHEN $kind = 'string' AND lower(trim($text)) IN ('true', 'false')"
                . " THEN lower(trim($text)) = 'true' ELSE " . $fail("'JSON_VALUE: a ' || $kind || ' is not a boolean'") . ' END',
        };

        return "(SELECT CASE WHEN $count IS NULL OR $count = 0 OR $kind = 'null' THEN NULL"
            . " WHEN $count > 1 THEN " . $fail("'JSON_VALUE: ' || $count || ' items, one expected'")
            . " WHEN $kind IN ('object', 'array') THEN " . $fail("'JSON_VALUE: an ' || $kind || ' is not a scalar'")
            . " ELSE $scalar END FROM (SELECT " . self::jsonItems($json, $steps, $types, $option['strict'], $null) . ' AS items) AS json)';
    }

    /**
     * JSON_EXISTS, FALSE ON ERROR; NULL for NULL.
     *
     * @param list<string> $steps
     * @param list<SqlType> $types
     * @param array{strict: bool} $option
     */
    private function jsonExists(string $json, array $steps, array $types, array $option): string
    {
        return "jsonb_array_length(" . self::jsonItems($json, $steps, $types, $option['strict'], true) . ') > 0';
    }

    /** @return array{strict: bool, type?: string, null?: bool, wrapper?: string} */
    private static function jsonOption(?string $option): array
    {
        /** @var array{strict: bool, type?: string, null?: bool, wrapper?: string} */
        return json_decode((string) $option, true, flags: JSON_THROW_ON_ERROR);
    }

    /** A decimal's text without the zeros after the point: 18.500 is 18.5, 18.000 is 18. */
    private static function trimmed(string $text): string
    {
        return "CASE WHEN $text LIKE '%.%' THEN rtrim(rtrim($text, '0'), '.') ELSE $text END";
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
}
