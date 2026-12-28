<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\ArrayOf;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;

/**
 * Arrays in MySQL (docs/arrays.md): a JSON array. Numbers are kept as numbers of JSON — exactly, being
 * put in by CAST(… AS DECIMAL), never parsed from text, which would make them doubles; elements are read
 * by JSON_TABLE as their type, strings compared as our strings are.
 *
 * @internal
 */
final class MySqlArrays
{
    private const STRING = 'LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_as_cs';

    /** A moment in an array: seconds since 1970, the same for one moment in any zone (docs/arrays.md). */
    private const MOMENT = 'DECIMAL(17, 6)';

    /**
     * A moment as seconds since 1970: the session's zone says which moment a local time is, as for a
     * TIMESTAMP column. Before 1970 or past MySQL's TIMESTAMP — an error, as such a column gives; not 0.
     */
    private static function moment(string $value): string
    {
        $time = "CAST($value AS DATETIME(6))";

        return "CASE WHEN $time IS NULL THEN NULL WHEN UNIX_TIMESTAMP($time) > 0 THEN CAST(UNIX_TIMESTAMP($time) AS " . self::MOMENT . ')'
            . " ELSE CAST(UUID_TO_BIN(CONCAT('timestamp out of range: ', $time)) AS " . self::MOMENT . ') END';
    }

    /**
     * A time of day as an array keeps it: '03:04:05', or '03:04:05.500000' with a fraction. Not one, or out of
     * a day (MySQL's TIME goes to 838 hours) — an error, as PostgreSQL's time gives; not NULL.
     */
    private static function time(string $value, int $fraction): string
    {
        $time = sprintf('CAST(%s AS TIME(%d))', $value, $fraction);

        return "CASE WHEN $value IS NULL THEN NULL WHEN $time >= '00:00:00' AND $time <= '24:00:00' THEN TIME_FORMAT($time, '" . ($fraction === 0 ? '%H:%i:%s' : '%H:%i:%s.%f') . "')"
            . ' ELSE ' . MySqlRefusal::fail("CONCAT('not a time of day: ', $value)", 'CHAR') . ' END';
    }

    /** Mixed intervals compared as docs/intervals.md says: NULL when it depends on the date. */
    private static function intervalLess(string $op, string $x, string $y): string
    {
        return IntervalOrder::compare($op, $x, $y, 'DECIMAL(65, 0)', MySqlDates::monthDays(...));
    }

    /** An element as read from the array, as a value: a moment back in the session's zone. */
    public static function read(string $x, ?ColumnType $column): string
    {
        return $column !== null && $column->kind === TypeKind::DateTime && $column->timeZone ? "FROM_UNIXTIME($x)" : $x;
    }

    /** The type an element is read as by JSON_TABLE. */
    public static function element(SqlType $type, ?ColumnType $column = null): string
    {
        return match ($type) {
            SqlType::Integer, SqlType::Months, SqlType::Duration => 'BIGINT', // an interval is its number (docs/arrays.md)
            SqlType::Interval => 'DECIMAL(65, 0)',
            SqlType::Numeric => $column?->kind === TypeKind::Decimal ? sprintf('DECIMAL(%d, %d)', $column->precision, $column->scale) : 'DECIMAL(65, 30)',
            SqlType::Float => 'DOUBLE',
            SqlType::String => self::STRING,
            SqlType::Boolean => 'BOOLEAN',
            SqlType::DateTime => match (true) {
                $column?->kind === TypeKind::Date => 'DATE',
                $column !== null && $column->timeZone => self::MOMENT,
                default => 'DATETIME(6)',
            },
            SqlType::Array, SqlType::Json => 'JSON',
            default => throw new \LogicException('An array of ' . $type->value . '.'),
        };
    }

    /** An element as a JSON value of its kind: a number by CAST, a boolean as true / false, an array as it is. */
    public static function json(string $value, SqlType $type, ?ColumnType $column = null): string
    {
        return match ($type) {
            SqlType::Array => "COALESCE($value, CAST('null' AS JSON))",
            // dates as text of one width: they sort and compare as text too
            SqlType::DateTime => match (true) {
                $column?->kind === TypeKind::Date => "DATE_FORMAT(CAST($value AS DATE), '%Y-%m-%d')",
                $column !== null && $column->timeZone => self::moment($value),
                default => "DATE_FORMAT(CAST($value AS DATETIME(6)), '%Y-%m-%dT%H:%i:%s.%f')", // as PostgreSQL's, as JSON writes times
            },
            // a uuid as PostgreSQL writes it: in small letters; a time of day as its text, as PostgreSQL's
            SqlType::String => match ($column?->kind) {
                TypeKind::Uuid => "LOWER($value)",
                TypeKind::Time => self::time($value, (int) $column->fraction),
                default => $value,
            },
            SqlType::Integer, SqlType::Months, SqlType::Duration => "CAST($value AS SIGNED)",
            SqlType::Interval => "CAST($value AS DECIMAL(65, 0))",
            SqlType::Numeric => 'CAST(' . $value . ' AS ' . self::element($type, $column) . ')',
            SqlType::Float => "CAST($value AS DOUBLE)",
            SqlType::Boolean => "CASE WHEN $value THEN CAST('true' AS JSON) WHEN NOT $value THEN CAST('false' AS JSON) END",
            default => $value,
        };
    }

    /**
     * An array of arrays: the same JSON, its elements arrays. At, count, trim, ||, SET a[i] as for any array;
     * = element by element down to the leaves, as the standard says.
     *
     * @param list<string> $args
     * @param \Closure(string, string): string $fail
     */
    public static function nested(Func $fn, ArrayOf $of, array $args, \Closure $fail): string
    {
        $a = $args[0] ?? 'NULL';
        $b = $args[1] ?? 'NULL';

        return match ($fn) {
            Func::ArrayAt, Func::JsonArrayAt => '(SELECT CASE WHEN v.a IS NULL OR v.i IS NULL' . ($fn === Func::JsonArrayAt ? ' OR v.i > JSON_LENGTH(v.a)' : '')
                . ' THEN NULL WHEN v.i BETWEEN 1 AND JSON_LENGTH(v.a)'
                . " THEN NULLIF(JSON_EXTRACT(v.a, CONCAT('\$[', v.i - 1, ']')), CAST('null' AS JSON)) ELSE "
                . $fail("CONCAT('array element error: ', v.i, ' of ', JSON_LENGTH(v.a))", 'JSON') . " END FROM (SELECT (SELECT $a) AS a, (SELECT $b) AS i) AS v)",
            Func::ArrayCount, Func::ArrayTrim, Func::ArrayConcat => self::call($fn, SqlType::String, null, $args, $fail) ?? throw new \LogicException('No array function.'),
            Func::ArrayWith => self::call($fn, SqlType::Array, null, $args, $fail) ?? throw new \LogicException('No array function.'),
            Func::ArrayEquals => self::equal($a, $b, $of, 0),
            Func::ArrayHas => '(SELECT CASE WHEN ' . self::isNull('hv.a') . ' THEN NULL ELSE ' . self::has('hv.a', 'hv.y', $of, 0) . " END FROM (SELECT (SELECT $a) AS a, (SELECT $b) AS y) AS hv)",
            Func::ArrayContains, Func::ArrayOverlaps => '(SELECT CASE WHEN ' . self::isNull('cv.a') . ' OR ' . self::isNull('cv.b') . ' THEN NULL ELSE (SELECT '
                . ($fn === Func::ArrayContains
                    ? 'CASE WHEN SUM(c.r = 0) > 0 THEN FALSE WHEN SUM(c.r IS NULL) > 0 THEN NULL ELSE TRUE END'
                    : 'CASE WHEN SUM(c.r = 1) > 0 THEN TRUE WHEN SUM(c.r IS NULL) > 0 THEN NULL ELSE FALSE END')
                . ' FROM (SELECT ' . self::has('cv.a', 'q.x', $of, 0) . " AS r FROM JSON_TABLE(cv.b, '\$[*]' COLUMNS (x JSON PATH '\$' NULL ON EMPTY)) AS q) AS c) END"
                . " FROM (SELECT (SELECT $a) AS a, (SELECT $b) AS b) AS cv)",
            Func::ArrayLess, Func::ArrayLessOrEquals, Func::ArrayGreater, Func::ArrayGreaterOrEquals => '(' . self::compare($a, $b, $of, 0) . ' ' . PostgresArrays::operators($fn)[0] . ' 0)',
            default => throw new \EugeneErg\Preparer\Exception\PlacementException(
                \EugeneErg\Preparer\Exception\PlacementError::FeatureNotSupported,
                'This operation on an array of arrays: not yet (docs/arrays.md).',
            ),
        };
    }

    /*
     * The values a derived table takes from the row outside are each a subquery of their own — (SELECT $a) AS
     * a: MySQL 8.0 refuses a column of the outer row read both there and in a derived table further down
     * ("Reference 'm' not supported (forward reference in item list)"), as in $t->m->equals(f($t->m)).
     */

    /** A JSON value that is no array: SQL's NULL or JSON's null. */
    private static function isNull(string $v): string
    {
        return "($v IS NULL OR JSON_TYPE($v) = 'NULL')";
    }

    /** Some element of JSON array $a equals $y, as = says: TRUE; none, but one is unknown: NULL; else FALSE. */
    private static function has(string $a, string $y, ArrayOf $of, int $level): string
    {
        return "(SELECT CASE WHEN SUM(t$level.r = 1) > 0 THEN TRUE WHEN SUM(t$level.r IS NULL) > 0 THEN NULL ELSE FALSE END"
            . ' FROM (SELECT ' . self::equal("h$level.x", $y, $of->inner(), $level + 1) . " AS r FROM JSON_TABLE($a, '\$[*]' COLUMNS (x JSON PATH '\$' NULL ON EMPTY)) AS h$level) AS t$level)";
    }

    /**
     * How JSON arrays x and y compare, as the standard orders rows: -1, 0, 1 at the first elements that are
     * not equal; NULL when one of those is NULL or unknown; all equal up to the shorter — by their counts.
     * The first such element: its comparison, or 9 for NULL, as LIMIT 1 gives NULL for none too.
     */
    private static function compare(string $x, string $y, ArrayOf $of, int $level): string
    {
        $m = "m$level";
        $e = "ce$level";
        $f = "cf$level";
        $leaf = $of->nested() ? 'JSON' : self::element($of->elementType(), $of->element);
        $element = $of->nested()
            ? self::compare("$e.x", "$f.x", $of->inner(), $level + 1)
            : ($of->elementType() === SqlType::Interval
                ? "CASE WHEN $e.x IS NULL OR $f.x IS NULL THEN NULL WHEN $e.x = $f.x THEN 0 WHEN " . self::intervalLess('<', "$e.x", "$f.x") . ' THEN -1 WHEN ' . self::intervalLess('>', "$e.x", "$f.x") . ' THEN 1 END'
                : "CASE WHEN $e.x IS NULL OR $f.x IS NULL THEN NULL WHEN $e.x < $f.x THEN -1 WHEN $e.x > $f.x THEN 1 ELSE 0 END");
        $table = static fn (string $json, string $alias): string => "JSON_TABLE($json, '\$[*]' COLUMNS (n FOR ORDINALITY, x $leaf PATH '\$' NULL ON EMPTY)) AS $alias";
        $first = "(SELECT COALESCE(d$level.c, 9) FROM (SELECT $e.n, $element AS c FROM " . $table("w$level.x", $e) . ' JOIN ' . $table("w$level.y", $f)
            . " ON $e.n = $f.n) AS d$level WHERE NOT (d$level.c <=> 0) ORDER BY d$level.n LIMIT 1)";

        return '(SELECT CASE WHEN ' . self::isNull("$m.x") . ' OR ' . self::isNull("$m.y") . ' THEN NULL'
            . " WHEN $m.k = 9 THEN NULL ELSE COALESCE($m.k, SIGN(CAST(JSON_LENGTH($m.x) AS SIGNED) - JSON_LENGTH($m.y))) END"
            . " FROM (SELECT w$level.x, w$level.y, $first AS k FROM (SELECT (SELECT $x) AS x, (SELECT $y) AS y) AS w$level) AS $m)";
    }

    /** CAST of an array of arrays: the leaves cast, the arrays kept — NULL ones too; in their order. */
    public static function castNested(string $json, ArrayOf $from, ArrayOf $to): string
    {
        $cast = static fn (string $array, ArrayOf $f, int $depth): string => self::cast($array, $f->elementType(), $f->element, ...self::at($to, $depth));

        return self::mapNested($json, $from, $cast);
    }

    /** @return array{SqlType, ColumnType} the leaf type of $of's array at $depth levels down */
    private static function at(ArrayOf $of, int $depth): array
    {
        for (; $depth > 0; --$depth) {
            $of = $of->inner();
        }

        return [$of->elementType(), $of->element];
    }

    /**
     * An array of arrays rebuilt in its order, each array of values made by $leaf (its JSON, its type, its
     * depth); NULL arrays kept. Of an array of values — $leaf of it.
     *
     * @param \Closure(string, ArrayOf, int): string $leaf
     */
    private static function mapNested(string $json, ArrayOf $of, \Closure $leaf, int $level = 0): string
    {
        if (!$of->nested()) {
            return $leaf($json, $of, $level);
        }

        $value = 'CASE WHEN ' . self::isNull("x$level.v") . " THEN CAST('null' AS JSON) ELSE " . self::mapNested("x$level.v", $of->inner(), $leaf, $level + 1) . ' END';

        return '(SELECT CASE WHEN ' . self::isNull("y$level.j") . ' THEN NULL ELSE COALESCE((SELECT JSON_ARRAYAGG(' . $value . ") OVER (ORDER BY x$level.n ROWS BETWEEN UNBOUNDED PRECEDING AND UNBOUNDED FOLLOWING)"
            . " FROM JSON_TABLE(y$level.j, '\$[*]' COLUMNS (n FOR ORDINALITY, v JSON PATH '\$' NULL ON EMPTY)) AS x$level LIMIT 1), JSON_ARRAY()) END FROM (SELECT (SELECT $json) AS j) AS y$level)";
    }

    /**
     * An array as the JSON of toJson() (docs/arrays.md): as MySQL keeps it, but a moment, kept as seconds,
     * written as a time in UTC.
     */
    public static function export(string $json, ArrayOf $of): string
    {
        $leaf = $of->leaf();

        // an interval as ISO 8601 text (IntervalText); a moment, kept as seconds, as a time in UTC
        $text = match (true) {
            in_array($leaf->sqlType(), [SqlType::Months, SqlType::Duration, SqlType::Interval], true) => static fn (string $x, ArrayOf $o): string
                => IntervalText::write($x, $o->elementType(), static fn (string $n): string => "CAST($n AS CHAR)", MySqlDates::intervalMonths(...), MySqlDates::intervalTime(...)),
            $leaf->kind === TypeKind::DateTime && $leaf->timeZone => static fn (string $x): string
                => "DATE_FORMAT(DATE_ADD(CAST('1970-01-01' AS DATETIME(6)), INTERVAL ROUND($x * 1000000) MICROSECOND), '%Y-%m-%dT%H:%i:%s.%f+00:00')",
            default => null,
        };

        if ($text === null) {
            return $json;
        }

        // JSON_TABLE takes a column, not a subquery: the array through a derived table, as a subquery of its own
        return self::mapNested($json, $of, static fn (string $array, ArrayOf $o): string => '(SELECT CASE WHEN xv.xa IS NULL THEN NULL ELSE COALESCE((SELECT JSON_ARRAYAGG('
            . $text('xj.x', $o) . ') OVER (ORDER BY xj.n ROWS BETWEEN UNBOUNDED PRECEDING AND UNBOUNDED FOLLOWING) FROM JSON_TABLE(xv.xa, \'$[*]\' COLUMNS (n FOR ORDINALITY, x '
            . self::element($o->elementType(), $o->element) . " PATH '\$' ERROR ON ERROR)) AS xj LIMIT 1), JSON_ARRAY()) END FROM (SELECT (SELECT $array) AS xa) AS xv)");
    }


    /**
     * A JSON array as an array of $of, each element checked to be of its kind (docs/arrays.md): JSON null in
     * it — NULL; SQL NULL — NULL; anything else fails.
     *
     * @param \Closure(string, string): string $fail
     */
    public static function import(string $json, ArrayOf $of, \Closure $fail, int $level = 0): string
    {
        $u = "u$level";
        $failure = static fn (string $what, string $type): string => $fail("CONCAT('cannot read a JSON array of $what: ', CAST($u.v AS CHAR))", $type);

        if ($of->nested()) {
            $value = "CASE WHEN JSON_TYPE($u.v) = 'NULL' THEN NULL WHEN JSON_TYPE($u.v) <> 'ARRAY' THEN " . $failure('arrays', 'JSON')
                . ' ELSE ' . self::import("$u.v", $of->inner(), $fail, $level + 1) . ' END';
        } else {
            [$what, $type, $checks, $value] = self::leafFromJson("$u.v", $of->element);
            $value = "CASE WHEN JSON_TYPE($u.v) = 'NULL' THEN NULL " . implode(' ', array_map(static fn (string $check): string => "WHEN $check THEN " . $failure($what, $type), $checks))
                . ' ELSE ' . self::json($value, $of->elementType(), $of->element) . ' END';
        }

        $i = "i$level";

        // elements that are JSON are there as they are
        if ($of->element->kind === TypeKind::Json) {
            return "(SELECT CASE WHEN $i.j IS NULL OR JSON_TYPE($i.j) = 'ARRAY' THEN $i.j ELSE " . $fail("CONCAT('not a JSON array: ', CAST($i.j AS CHAR))", 'JSON') . " END FROM (SELECT (SELECT CAST($json AS JSON)) AS j) AS $i)";
        }

        return "(SELECT CASE WHEN $i.j IS NULL THEN NULL WHEN JSON_TYPE($i.j) <> 'ARRAY' THEN " . $fail("CONCAT('not a JSON array: ', CAST($i.j AS CHAR))", 'JSON')
            . " ELSE COALESCE((SELECT JSON_ARRAYAGG($value) OVER (ORDER BY $u.n ROWS BETWEEN UNBOUNDED PRECEDING AND UNBOUNDED FOLLOWING)"
            . " FROM JSON_TABLE($i.j, '\$[*]' COLUMNS (n FOR ORDINALITY, v JSON PATH '\$' NULL ON EMPTY)) AS $u LIMIT 1), JSON_ARRAY()) END FROM (SELECT (SELECT CAST($json AS JSON)) AS j) AS $i)";
    }

    /**
     * A JSON value as an element of $type: what it is called, the type its failure is, the checks that fail
     * it (in their order), the value as SQL — given to json() to be written.
     *
     * @return array{string, string, list<string>, string}
     */
    private static function leafFromJson(string $v, ColumnType $type): array
    {
        $kind = "JSON_TYPE($v)";
        $number = "$kind NOT IN ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL')";
        // a number by its text: a double of JSON cast to DECIMAL would bring its binary digits
        $decimal = "CAST(CAST($v AS CHAR) AS DECIMAL(65, 30))";
        $text = "JSON_UNQUOTE($v)";
        $date = '[0-9]{4}-[0-9]{2}-[0-9]{2}';
        $time = $date . '[ T][0-9]{2}:[0-9]{2}:[0-9]{2}([.][0-9]{1,6}){0,1}'; // no ? in SQL text: it would be read as a parameter
        $regexp = static fn (string $pattern): string => "NOT REGEXP_LIKE($text, '^$pattern\$', 'c')";

        return match ($type->kind) {
            TypeKind::Integer => ['integers', 'SIGNED', [$number, "$decimal <> FLOOR($decimal)", "$decimal NOT BETWEEN -9223372036854775808 AND 9223372036854775807"], $decimal],
            TypeKind::Decimal => ['numbers', self::element(SqlType::Numeric, $type), [$number, sprintf('ABS(ROUND(%s, %d)) >= POW(10, %d)', $decimal, $type->scale, (int) $type->precision - (int) $type->scale)], $decimal],
            TypeKind::Float => ['numbers', 'DOUBLE', [$number], "CAST(CAST($v AS CHAR) AS DOUBLE)"],
            TypeKind::Boolean => ['booleans', 'JSON', ["$kind <> 'BOOLEAN'"], "($v = CAST('true' AS JSON))"],
            TypeKind::Months, TypeKind::Duration, TypeKind::Interval => (static function () use ($kind, $text, $type): array {
                $part = static fn (string $t, bool $time): string => $time ? "IF(LOCATE('T', $t) > 0, SUBSTRING_INDEX($t, 'T', -1), '')" : "SUBSTRING_INDEX($t, 'T', 1)";
                [$checks, $value] = IntervalText::read(
                    $text,
                    $type->sqlType(),
                    static fn (string $t, string $unit, bool $time): string => 'REPLACE(REGEXP_SUBSTR(' . $part($t, $time) . ", '[-]{0,1}[0-9]+([.][0-9]{1,6}){0,1}$unit'), '$unit', '')",
                    static fn (string $t): string => "REGEXP_LIKE($t, '" . IntervalText::PATTERN . "', 'c')",
                    'DECIMAL(65, 6)',
                );

                return ['intervals', $type->kind === TypeKind::Interval ? 'DECIMAL(65, 0)' : 'SIGNED', ["$kind <> 'STRING'", ...$checks], $value];
            })(),
            TypeKind::Time => ['times of day', 'CHAR', ["$kind <> 'STRING'", $regexp('[0-9]{2}:[0-9]{2}:[0-9]{2}([.][0-9]{1,6}){0,1}')], $text],
            TypeKind::Uuid => ['uuids', 'CHAR', ["$kind <> 'STRING'", $regexp('[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}')], $text],
            TypeKind::Date => ['dates', 'CHAR', ["$kind <> 'STRING'", $regexp($date), "CAST($text AS DATE) IS NULL"], "CAST($text AS DATE)"],
            // a time with a zone is a moment, one without a time of a clock: neither is taken for the other
            TypeKind::DateTime => $type->timeZone
                ? ['moments', self::MOMENT, ["$kind <> 'STRING'", $regexp($time . '[+-][0-9]{2}:[0-9]{2}'), "CAST($text AS DATETIME(6)) IS NULL"], "CAST($text AS DATETIME(6))"]
                : ['times', 'CHAR', ["$kind <> 'STRING'", $regexp($time), "CAST($text AS DATETIME(6)) IS NULL"], "CAST($text AS DATETIME(6))"],
            TypeKind::Json => ['JSON', 'JSON', [], $v],
            default => ['strings', 'CHAR', ["$kind <> 'STRING'"], $text],
        };
    }

    /**
     * A JSON value as one of $type (JsonMember).
     *
     * @param \Closure(string, string): string $fail
     */
    public static function member(string $json, ColumnType $type, \Closure $fail): string
    {
        if ($type->kind === TypeKind::Json) {
            return "NULLIF($json, CAST('null' AS JSON))";
        }

        [$what, , $checks, $value] = self::leafFromJson('m.v', $type);
        [$as, $value] = match ($type->sqlType()) {
            SqlType::Boolean => ['SIGNED', $value],
            SqlType::DateTime => [$type->kind === TypeKind::Date ? 'DATE' : 'DATETIME(6)', $value],
            SqlType::Integer, SqlType::Months, SqlType::Duration => ['SIGNED', self::json($value, $type->sqlType(), $type)],
            SqlType::Interval => ['DECIMAL(65, 0)', self::json($value, $type->sqlType(), $type)],
            SqlType::Numeric, SqlType::Float => [self::element($type->sqlType(), $type), self::json($value, $type->sqlType(), $type)],
            SqlType::Time => ['TIME(6)', 'CAST(' . self::json($value, SqlType::String, $type) . ' AS TIME(6))'],
            default => ['CHAR', self::json($value, $type->sqlType(), $type)],
        };
        $failure = $fail("CONCAT('cannot read JSON as $what: ', CAST(m.v AS CHAR))", $as);

        return "(SELECT CASE WHEN JSON_TYPE(m.v) = 'NULL' THEN NULL " . implode(' ', array_map(static fn (string $check): string => "WHEN $check THEN $failure", $checks)) . " ELSE $value END FROM (SELECT $json AS v) AS m)";
    }

    /** The same arrays with leaves of another type. */
    private static function withLeaf(ArrayOf $of, ColumnType $leaf): ArrayOf
    {
        return new ArrayOf($of->nested() ? ColumnType::array(self::withLeaf($of->inner(), $leaf)->element) : $leaf);
    }

    /** x = y of JSON arrays as the standard says: element by element, a NULL anywhere it decides — NULL. */
    private static function equal(string $x, string $y, ArrayOf $of, int $level): string
    {
        $p = "p$level";
        $e = "e$level";
        $f = "f$level";
        $leaf = $of->nested() ? 'JSON' : self::element($of->elementType(), $of->element);
        $elements = $of->nested()
            ? self::equal("$e.x", "$f.x", $of->inner(), $level + 1)
            : "CASE WHEN $e.x IS NULL OR $f.x IS NULL THEN NULL ELSE $e.x = $f.x END";
        $table = static fn (string $json, string $alias): string
            => "JSON_TABLE($json, '\$[*]' COLUMNS (n FOR ORDINALITY, x $leaf PATH '\$' NULL ON EMPTY)) AS $alias";
        $null = static fn (string $v): string => "($v IS NULL OR JSON_TYPE($v) = 'NULL')";

        return '(SELECT CASE WHEN ' . $null("$p.x") . ' OR ' . $null("$p.y") . " THEN NULL WHEN JSON_LENGTH($p.x) <> JSON_LENGTH($p.y) THEN FALSE"
            . " ELSE (SELECT CASE WHEN SUM(s$level.r = 0) > 0 THEN FALSE WHEN SUM(s$level.r IS NULL) > 0 THEN NULL ELSE TRUE END"
            . " FROM (SELECT (SELECT $elements) AS r FROM " . $table("$p.x", $e) . ' JOIN ' . $table("$p.y", $f) . " ON $e.n = $f.n) AS s$level) END"
            . " FROM (SELECT (SELECT $x) AS x, (SELECT $y) AS y) AS $p)";
    }

    /** @param list<string> $elements */
    public static function value(array $elements, ArrayOf $of): string
    {
        return 'JSON_ARRAY(' . implode(', ', array_map(static fn (string $e): string => self::json($e, $of->elementType(), $of->element), $elements)) . ')';
    }

    /**
     * @param list<string> $args
     * @param \Closure(string, string): string $fail an expression of a type that fails with a reason
     */
    public static function call(Func $fn, SqlType $type, ?ColumnType $decimal, array $args, \Closure $fail): ?string
    {
        $a = $args[0] ?? 'NULL';
        $b = $args[1] ?? 'NULL';
        $x = self::element($type, $decimal);
        $table = static fn (string $array, string $alias, string $element = ''): string
            => "JSON_TABLE($array, '\$[*]' COLUMNS (n FOR ORDINALITY, x " . ($element === '' ? $x : $element) . " PATH '\$' ERROR ON ERROR)) AS $alias";
        $has = static fn (string $array, string $value): string
            => "(SELECT CASE WHEN SUM(p.x = $value) > 0 THEN 1 WHEN SUM(p.x IS NULL OR $value IS NULL) > 0 THEN NULL ELSE 0 END FROM " . $table($array, 'p') . ')';

        return match ($fn) {
            Func::ArrayAt, Func::JsonArrayAt => '(SELECT CASE WHEN v.a IS NULL OR v.i IS NULL' . ($fn === Func::JsonArrayAt ? ' OR v.i > JSON_LENGTH(v.a)' : '')
                . ' THEN NULL WHEN v.i BETWEEN 1 AND JSON_LENGTH(v.a) THEN (SELECT ' . ($type === SqlType::String ? MySqlText::computed('j.x') : self::read('j.x', $decimal)) . ' FROM '
                . $table('v.a', 'j') . ' WHERE j.n = v.i) ELSE ' . $fail("CONCAT('array element error: ', v.i, ' of ', JSON_LENGTH(v.a))", $type === SqlType::Numeric ? $x : self::castName($type))
                . " END FROM (SELECT (SELECT $a) AS a, (SELECT $b) AS i) AS v)",
            Func::ArrayCount => "JSON_LENGTH($a)",
            Func::ArrayTrim => '(SELECT CASE WHEN v.a IS NULL OR v.i IS NULL THEN NULL WHEN v.i < 0 OR v.i > JSON_LENGTH(v.a) THEN '
                . $fail("CONCAT('array element error: trim ', v.i, ' of ', JSON_LENGTH(v.a))", 'JSON')
                . " WHEN v.i = JSON_LENGTH(v.a) THEN JSON_ARRAY() ELSE JSON_EXTRACT(v.a, CONCAT('\$[0 to ', JSON_LENGTH(v.a) - v.i - 1, ']')) END"
                . " FROM (SELECT (SELECT $a) AS a, (SELECT $b) AS i) AS v)",
            Func::ArrayWith => '(SELECT CASE WHEN v.a IS NULL OR v.i IS NULL OR v.i < 1 THEN '
                . $fail("CONCAT('null value in array target or array element error: ', COALESCE(v.i, 'NULL'))", 'JSON')
                . " WHEN v.i <= JSON_LENGTH(v.a) THEN JSON_SET(v.a, CONCAT('\$[', v.i - 1, ']'), v.x)"
                . " WHEN v.i = JSON_LENGTH(v.a) + 1 THEN JSON_ARRAY_APPEND(v.a, '\$', v.x)"
                . " ELSE JSON_ARRAY_APPEND(JSON_MERGE_PRESERVE(v.a, CAST(CONCAT('[', REPEAT('null,', v.i - JSON_LENGTH(v.a) - 2), 'null]') AS JSON)), '\$', v.x) END"
                . " FROM (SELECT (SELECT $a) AS a, (SELECT $b) AS i, " . self::json($args[2] ?? 'NULL', $type, $decimal) . ' AS x) AS v)',
            Func::ArrayConcat => "(SELECT CASE WHEN v.a IS NULL OR v.b IS NULL THEN NULL ELSE JSON_MERGE_PRESERVE(v.a, v.b) END FROM (SELECT (SELECT $a) AS a, (SELECT $b) AS b) AS v)",
            Func::ArrayEquals => '(SELECT CASE WHEN v.a IS NULL OR v.b IS NULL THEN NULL WHEN JSON_LENGTH(v.a) <> JSON_LENGTH(v.b) THEN FALSE'
                . ' ELSE (SELECT CASE WHEN SUM(p.x <> q.x) > 0 THEN FALSE WHEN SUM(p.x IS NULL OR q.x IS NULL) > 0 THEN NULL ELSE TRUE END FROM '
                . $table('v.a', 'p') . ' JOIN ' . $table('v.b', 'q') . " ON p.n = q.n) END FROM (SELECT (SELECT $a) AS a, (SELECT $b) AS b) AS v)",
            Func::ArrayLess, Func::ArrayLessOrEquals, Func::ArrayGreater, Func::ArrayGreaterOrEquals => self::ordered($fn, $a, $b, $table, $type === SqlType::Interval),
            Func::ArrayHas => "(SELECT CASE WHEN v.a IS NULL THEN NULL ELSE " . $has('v.a', 'v.y') . ' = 1 END FROM (SELECT ' . $a . ' AS a, '
                . match (true) {
                    $type === SqlType::String => $b,
                    $decimal !== null && $decimal->timeZone => self::moment($b),
                    default => 'CAST(' . $b . ' AS ' . self::castName($type) . ')',
                } . ' AS y) AS v)',
            Func::ArrayContains, Func::ArrayOverlaps => '(SELECT CASE WHEN v.a IS NULL OR v.b IS NULL THEN NULL ELSE (SELECT '
                . ($fn === Func::ArrayContains
                    ? 'CASE WHEN SUM(s.r = 0) > 0 THEN FALSE WHEN SUM(s.r IS NULL) > 0 THEN NULL ELSE TRUE END'
                    : 'CASE WHEN SUM(s.r = 1) > 0 THEN TRUE WHEN SUM(s.r IS NULL) > 0 THEN NULL ELSE FALSE END')
                . ' FROM (SELECT ' . $has('v.a', 'q.x') . ' AS r FROM ' . $table('v.b', 'q') . ") AS s) END FROM (SELECT (SELECT $a) AS a, (SELECT $b) AS b) AS v)",
            default => null,
        };
    }

    /** Elements a multi-valued index is made of, and compared by it as they are here: whole numbers, strings by their letters. */
    public static function isSearched(ColumnType $element): bool
    {
        return $element->kind === TypeKind::Integer
            || $element->kind === TypeKind::String && !$element->fixed && !$element->caseInsensitive && !$element->accentInsensitive;
    }

    public static function found(Func $fn, ColumnType $element, string $array, string $other): string
    {
        return match ($fn) {
            Func::ArrayHas => '(' . ($element->kind === TypeKind::Integer ? "CAST($other AS SIGNED)" : "CAST($other AS CHAR CHARACTER SET utf8mb4)") . " MEMBER OF ($array))",
            Func::ArrayContains => "JSON_CONTAINS($array, $other)",
            default => "JSON_OVERLAPS($array, $other)",
        };
    }

    /** CAST(a AS T ARRAY): each element read as the old type, written as the new, in its order. */
    public static function cast(string $array, SqlType $from, ?ColumnType $fromDecimal, SqlType $to, ?ColumnType $toDecimal): string
    {
        $value = self::json(self::convert(self::read('j.x', $fromDecimal), $from, $to), $to, $toDecimal);

        return "(SELECT CASE WHEN v.a IS NULL THEN NULL ELSE COALESCE((SELECT JSON_ARRAYAGG($value) OVER (ORDER BY j.n ROWS BETWEEN UNBOUNDED PRECEDING AND UNBOUNDED FOLLOWING) FROM "
            . "JSON_TABLE(v.a, '\$[*]' COLUMNS (n FOR ORDINALITY, x " . self::element($from, $fromDecimal) . " PATH '\$' ERROR ON ERROR)) AS j LIMIT 1), JSON_ARRAY()) END FROM (SELECT (SELECT $array) AS a) AS v)";
    }

    private static function convert(string $value, SqlType $from, SqlType $to): string
    {
        return match (true) {
            $from === $to => $value,
            $to === SqlType::String && $from === SqlType::Boolean => "CASE WHEN $value THEN 'true' WHEN NOT $value THEN 'false' END",
            $to === SqlType::String => "CAST($value AS CHAR)",
            $to === SqlType::Boolean => "($value <> 0)",
            default => $value,
        };
    }

    /**
     * a < b and the like: k — the first place where the elements are not equal (unknown counts too), then
     * the elements there, read as their type.
     *
     * @param \Closure(string, string, string=): string $table
     */
    private static function ordered(Func $fn, string $a, string $b, \Closure $table, bool $mixed = false): string
    {
        [$op, $strict] = PostgresArrays::operators($fn);
        $less = $mixed ? self::intervalLess($strict, 'v.x', 'v.y') : "v.x $strict v.y";

        return '(SELECT CASE WHEN v.a IS NULL OR v.b IS NULL THEN NULL'
            . " WHEN v.k IS NULL THEN JSON_LENGTH(v.a) $op JSON_LENGTH(v.b)"
            . " WHEN v.x IS NULL OR v.y IS NULL THEN NULL ELSE $less END"
            . ' FROM (SELECT w.a, w.b, w.k, (SELECT p.x FROM ' . $table('w.a', 'p') . ' WHERE p.n = w.k) AS x,'
            . ' (SELECT q.x FROM ' . $table('w.b', 'q') . ' WHERE q.n = w.k) AS y'
            . ' FROM (SELECT u.a, u.b, (SELECT MIN(p.n) FROM ' . $table('u.a', 'p') . ' JOIN ' . $table('u.b', 'q')
            . " ON p.n = q.n WHERE NOT (p.x = q.x) OR p.x IS NULL OR q.x IS NULL) AS k FROM (SELECT (SELECT $a) AS a, (SELECT $b) AS b) AS u) AS w) AS v)";
    }

    /**
     * The key arrays are sorted by. MySQL does not sort JSON arrays (it warns and sorts as it can), so
     * each element is written as text that sorts as the element does, one after another: a mark (1 — a
     * value, 2 — NULL, which is greater), then an integer as 16 hex digits offset to be positive, a decimal
     * as a sign and its digits at a fixed place, a string as its weight in our collation and a space,
     * a boolean as 0 or 1. The shorter array is a prefix of the longer: it comes first. A float has no
     * such text here.
     */
    public static function sort(string $array, ArrayOf $of, int $level = 0): string
    {
        // an inner array: its key between '1' and '0', which sorts before any element's mark — shorter first
        if ($of->nested()) {
            $inner = $of->inner();
            $key = self::sort("k$level.x", $inner, $level + 1);

            return '(SELECT CASE WHEN ' . self::isNull("z$level.j") . " THEN NULL ELSE CAST(COALESCE((SELECT GROUP_CONCAT(CASE WHEN " . self::isNull("k$level.x")
                . " THEN '2' ELSE CONCAT('1', $key, '0') END ORDER BY k$level.n SEPARATOR '') FROM JSON_TABLE(z$level.j, '\$[*]' COLUMNS (n FOR ORDINALITY, x JSON PATH '\$' NULL ON EMPTY)) AS k$level), '') AS BINARY) END"
                . " FROM (SELECT (SELECT $array) AS j) AS z$level)";
        }

        $type = $of->elementType();
        $value = match ($type) {
            SqlType::Integer, SqlType::Months, SqlType::Duration => "LPAD(HEX(CAST(j.x AS SIGNED) ^ 0x8000000000000000), 16, '0')",
            // a mixed interval sorts as its column does: months, then the time
            SqlType::Numeric, SqlType::Interval => "CONCAT(IF(j.x < 0, '0', '1'), LPAD(CAST(IF(j.x < 0, CAST('100000000000000000000000000000000000' AS DECIMAL(65, 30)) + j.x, j.x) AS DECIMAL(65, 30)), 66, '0'))",
            SqlType::String => "CONCAT(HEX(WEIGHT_STRING(j.x)), ' ')",
            SqlType::Boolean => "IF(j.x, '1', '0')",
            SqlType::DateTime => $of->element->timeZone ? "LPAD(CAST(j.x AS CHAR), 18, '0')" : "DATE_FORMAT(j.x, '%Y-%m-%d %H:%i:%s.%f')",
            default => throw new \EugeneErg\Preparer\Exception\PlacementException(
                \EugeneErg\Preparer\Exception\PlacementError::FeatureNotSupported,
                'Sorting by an array of floats in MySQL (docs/arrays.md).',
            ),
        };
        $element = $type === SqlType::Numeric ? 'DECIMAL(65, 30)' : self::element($type, $of->element);

        return "(SELECT CASE WHEN v.a IS NULL THEN NULL ELSE CAST(COALESCE((SELECT GROUP_CONCAT(CASE WHEN j.x IS NULL THEN '2' ELSE CONCAT('1', $value) END"
            . " ORDER BY j.n SEPARATOR '') FROM JSON_TABLE(v.a, '\$[*]' COLUMNS (n FOR ORDINALITY, x $element PATH '\$' ERROR ON ERROR)) AS j), '') AS BINARY) END"
            . " FROM (SELECT (SELECT $array) AS a) AS v)";
    }

    /**
     * UNNEST: JSON_TABLE of one array; of several, their numbers 1…longest, each array's element joined by
     * its number (none — NULL), in a LATERAL derived table.
     *
     * @param list<string> $arrays
     * @param list<ArrayOf> $of
     * @param list<string> $values
     */
    public static function unnest(array $arrays, array $of, string $alias, array $values, string $ordinality): string
    {
        $nested = array_filter($of, static fn (ArrayOf $o): bool => $o->nested()) !== [];

        // a moment is read back from its seconds: by an expression, which JSON_TABLE's columns cannot be
        $moments = array_filter($of, static fn (ArrayOf $o): bool => $o->element->timeZone) !== [];

        // a subquery in JSON_TABLE sees none of the sources before it, one in LATERAL does
        if (count($arrays) === 1 && !$nested && !$moments && !str_contains($arrays[0], '(SELECT ')) {
            return 'JSON_TABLE(' . $arrays[0] . ", '\$[*]' COLUMNS ($ordinality FOR ORDINALITY, " . $values[0] . ' '
                . self::element($of[0]->elementType(), $of[0]->element) . " PATH '\$' ERROR ON ERROR)) AS $alias";
        }

        $lengths = array_map(static fn (int $i): string => "COALESCE(JSON_LENGTH(w.a$i), 0)", array_keys($arrays));
        $longest = count($arrays) === 1 ? 'w.a0' : 'CASE ' . implode(' ', array_map(
            static fn (int $i): string => 'WHEN ' . $lengths[$i] . ' = GREATEST(' . implode(', ', $lengths) . ") THEN w.a$i",
            array_keys($arrays),
        )) . ' END';
        $joins = implode(' ', array_map(
            static fn (int $i): string => "LEFT JOIN JSON_TABLE(w.a$i, '\$[*]' COLUMNS (n FOR ORDINALITY, x " . self::element($of[$i]->elementType(), $of[$i]->element)
                . " PATH '\$' ERROR ON ERROR)) AS j$i ON j$i.n = k.n",
            array_keys($arrays),
        ));
        // an array of arrays gives each inner array as JSON; its null is no array: NULL
        $columns = implode(', ', array_map(
            static fn (int $i): string => ($of[$i]->nested() || $of[$i]->element->kind === TypeKind::Json ? "NULLIF(j$i.x, CAST('null' AS JSON))" : self::read("j$i.x", $of[$i]->element)) . ' AS ' . $values[$i],
            array_keys($arrays),
        ));
        $inputs = implode(', ', array_map(static fn (int $i): string => '(SELECT ' . $arrays[$i] . ") AS a$i", array_keys($arrays)));

        return "LATERAL (SELECT k.n AS $ordinality, $columns FROM (SELECT $inputs) AS w"
            . " JOIN JSON_TABLE($longest, '\$[*]' COLUMNS (n FOR ORDINALITY)) AS k $joins) AS $alias";
    }

    /**
     * ARRAY_AGG: the elements as JSON text joined by GROUP_CONCAT, which keeps the order; a NULL is the text
     * null, a row filtered out no text at all. Decimals go as strings and are made numbers after: parsed as
     * numbers they would be doubles.
     *
     * @param list<string> $order
     */
    public static function aggregate(string $value, array $order, ArrayOf $of, ?string $filter): string
    {
        $distinct = str_starts_with($value, 'DISTINCT ');
        $value = $distinct ? substr($value, 9) : $value;
        $type = $of->elementType();

        // arrays of decimals: as arrays of strings through the text, back to decimals after — their digits kept
        if ($of->nested() && self::leaf($of) === SqlType::Numeric) {
            $text = self::withLeaf($of, ColumnType::text());

            return self::castNested(self::aggregate(($distinct ? 'DISTINCT ' : '') . self::castNested($value, $of->inner(), $text->inner()), $order, $text, $filter), $text, $of);
        }

        $text = match ($type) {
            SqlType::Array => "CAST($value AS CHAR)",
            SqlType::DateTime => 'JSON_QUOTE(' . match (true) {
                $of->element->kind === TypeKind::Date => "DATE_FORMAT($value, '%Y-%m-%d')",
                $of->element->timeZone => 'CAST(' . self::moment($value) . ' AS CHAR)', // a string, made a number after: as a double it would lose microseconds
                default => "DATE_FORMAT($value, '%Y-%m-%dT%H:%i:%s.%f')",
            } . ')',
            SqlType::Integer, SqlType::Float, SqlType::Months, SqlType::Duration => "CAST($value AS CHAR)",
            SqlType::Boolean => "CASE WHEN $value THEN 'true' WHEN NOT $value THEN 'false' END",
            default => "JSON_QUOTE(CAST($value AS CHAR))",
        };
        $text = "COALESCE($text, 'null')";
        $text = $filter === null ? $text : "CASE WHEN $filter THEN $text END";
        $json = "CAST(CONCAT('[', GROUP_CONCAT(" . ($distinct ? 'DISTINCT ' : '') . $text . ($order === [] ? '' : ' ORDER BY ' . implode(', ', $order)) . " SEPARATOR ','), ']') AS JSON)";

        // a decimal, a moment, a mixed interval's code: past a double's digits — made numbers after, from strings
        if (!in_array($type, [SqlType::Numeric, SqlType::Interval], true) && !$of->element->timeZone) {
            return $json;
        }

        return '(SELECT JSON_ARRAYAGG(CAST(j.x AS ' . self::element($type, $of->element) . ')) OVER (ORDER BY j.n ROWS BETWEEN UNBOUNDED PRECEDING AND UNBOUNDED FOLLOWING)'
            . " FROM (SELECT (SELECT $json) AS t) AS w, JSON_TABLE(w.t, '\$[*]' COLUMNS (n FOR ORDINALITY, x " . self::STRING . " PATH '\$')) AS j LIMIT 1)";
    }

    /**
     * The JSON schema of a column of this array type, for its CHECK: the elements' kind and limits, the
     * most elements; the element's own type in $comment, so that the column is read back as it was made.
     */
    public static function schema(ColumnType $type): string
    {
        $element = $type->element ?? throw new \LogicException('An array without elements.');
        $schema = ['type' => 'array', '$comment' => ArraySpelling::of($element), 'items' => self::items($element)] + ($type->length === null ? [] : ['maxItems' => $type->length]);

        return (string) json_encode($schema, JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string, mixed> the schema of one element, NULL allowed */
    private static function items(ColumnType $element): array
    {
        return match ($element->kind) {
            TypeKind::Integer => ['type' => ['integer', 'null'], 'minimum' => $element->range()[0], 'maximum' => $element->range()[1]],
            TypeKind::Decimal, TypeKind::Float => ['type' => ['number', 'null']],
            TypeKind::Boolean => ['type' => ['boolean', 'null']],
            TypeKind::Months, TypeKind::Duration => ['type' => ['integer', 'null']],
            // a mixed interval's code is past BIGINT, which "integer" of MySQL's schemas stops at
            TypeKind::Interval => ['type' => ['number', 'null'], 'multipleOf' => 1],
            TypeKind::Date => ['type' => ['string', 'null'], 'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}$'],
            TypeKind::DateTime => $element->timeZone ? ['type' => ['number', 'null'], 'minimum' => 1] : ['type' => ['string', 'null'], 'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}[ T][0-9]{2}:[0-9]{2}:[0-9]{2}([.][0-9]+)?$'],
            TypeKind::Time => ['type' => ['string', 'null'], 'pattern' => '^[0-9]{2}:[0-9]{2}:[0-9]{2}([.][0-9]{6})?$'],
            TypeKind::Uuid => ['type' => ['string', 'null'], 'pattern' => '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'],
            TypeKind::Enum => ['enum' => [...$element->values, null]],
            TypeKind::Array => ['type' => ['array', 'null'], 'items' => self::items($element->element ?? throw new \LogicException('An array without elements.'))]
                + ($element->length === null ? [] : ['maxItems' => $element->length]),
            default => ['type' => ['string', 'null']] + ($element->length === null ? [] : ['maxLength' => $element->length]),
        };
    }

    /**
     * The JSON schema of a range column (MySqlRanges): "empty", or its ends and bounds; the ends' own type in
     * $comment, as an array's.
     */
    public static function rangeSchema(ColumnType $type): string
    {
        $element = $type->element ?? throw new \LogicException('A range without ends.');
        $end = self::items($element);
        $range = ['type' => 'object', 'required' => ['lower', 'upper', 'bounds'], 'additionalProperties' => false, 'properties' => [
            'lower' => $end, 'upper' => $end, 'bounds' => ['enum' => ['[)', '[]', '()', '(]']],
        ]];
        // a multirange: an array of ranges, none empty (MySqlMultiRanges)
        $schema = $type->kind === TypeKind::MultiRange
            ? ['$comment' => 'multirange of ' . ArraySpelling::of($element), 'type' => 'array', 'items' => $range]
            : ['$comment' => 'range of ' . ArraySpelling::of($element), 'anyOf' => [['enum' => ['empty']], $range]];

        return (string) json_encode($schema, JSON_UNESCAPED_SLASHES);
    }

    /** The array type a schema of ours describes; null when it is not one. */
    public static function fromSchema(string $schema): ?ColumnType
    {
        $data = json_decode($schema, true);

        if (is_array($data) && is_string($data['$comment'] ?? null) && str_starts_with($data['$comment'], 'multirange of ')) {
            $element = ArraySpelling::parse(substr($data['$comment'], 14));

            return $element === null ? null : ColumnType::multirangeOf($element);
        }

        if (is_array($data) && is_string($data['$comment'] ?? null) && str_starts_with($data['$comment'], 'range of ')) {
            $element = ArraySpelling::parse(substr($data['$comment'], 9));

            return $element === null ? null : ColumnType::rangeOf($element);
        }

        if (!is_array($data) || ($data['type'] ?? null) !== 'array' || !is_string($data['$comment'] ?? null)) {
            return null;
        }

        $element = ArraySpelling::parse($data['$comment']);
        $max = $data['maxItems'] ?? null;

        return $element === null ? null : ColumnType::array($element, is_int($max) ? $max : null);
    }

    private static function leaf(ArrayOf $of): SqlType
    {
        return $of->nested() ? self::leaf($of->inner()) : $of->elementType();
    }

    /** The CAST target of an element. */
    private static function castName(SqlType $type): string
    {
        return match ($type) {
            SqlType::Integer, SqlType::Boolean => 'SIGNED',
            SqlType::Numeric => 'DECIMAL(65, 30)',
            SqlType::Float => 'DOUBLE',
            default => 'CHAR',
        };
    }
}
