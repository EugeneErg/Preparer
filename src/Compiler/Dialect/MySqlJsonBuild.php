<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;

/**
 * JSON made of values in MySQL as PostgreSQL makes it: booleans true and false, dates with a T, rows in an order, NULLs
 * left out (docs/functions.md, JSON).
 *
 * @internal
 */
final class MySqlJsonBuild
{
    /** A value as it stands inside JSON; a number keeps its digits. */
    public static function value(string $sql, SqlType $type, ?ColumnType $column): string
    {
        // 10:20:30.500000 is 10:20:30.5, and .000000 nothing
        $short = static fn (string $time): string => "TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM $time))";

        return match (true) {
            $type === SqlType::Array, $type === SqlType::Numeric => $sql,
            $type === SqlType::DateTime && $column?->kind !== TypeKind::Date && $column !== null && $column->timeZone
                => 'CONCAT(' . $short("DATE_FORMAT(CONVERT_TZ($sql, @@session.time_zone, '+00:00'), '%Y-%m-%dT%H:%i:%s.%f')") . ", '+00:00')",
            $type === SqlType::DateTime && $column?->kind !== TypeKind::Date => $short(MySqlArrays::json($sql, $type, $column)),
            $type === SqlType::Time => $short("TIME_FORMAT(CAST($sql AS TIME(6)), '%H:%i:%s.%f')"),
            default => MySqlArrays::json($sql, $type, $column),
        };
    }

    /**
     * JSON_ARRAYAGG has no order and keeps NULLs: the rows are gathered with what they are sorted by, and gathered again
     * out of that. Their JSON is not made text on the way, so numbers keep their digits.
     *
     * @param list<string> $keys
     * @param list<SqlType> $types
     * @param \Closure(list<string>): string $orderBy
     */
    public static function array(string $value, array $keys, array $types, bool $nulls, ?string $filter, \Closure $orderBy): string
    {
        $row = "'v', $value, 'a', $value IS NULL";
        $columns = "v JSON PATH '\$.v', a INT PATH '\$.a'";
        $read = [];

        foreach ($keys as $i => $key) {
            $row .= ", 'k$i', $key" . ($types[$i] === SqlType::Integer ? ' + 0' : ''); // of an enum — its place, not its text
            $columns .= ", k$i " . match ($types[$i]) {
                SqlType::String => 'LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_as_cs',
                SqlType::DateTime => 'DATETIME(6)',
                SqlType::Time => 'TIME(6)',
                SqlType::Integer, SqlType::Numeric, SqlType::Boolean, SqlType::Months, SqlType::Duration, SqlType::Interval => 'DECIMAL(65, 30)',
                SqlType::Float => 'DOUBLE',
                default => 'JSON', // sorted as its own kind is
            } . " PATH '\$.k$i'";
            $read[] = $types[$i] === SqlType::Unknown ? "NULLIF(j.k$i, CAST('null' AS JSON))" : 'j.k' . $i;
        }

        $rows = self::rows($row, $filter);
        $all = $keys === [] ? '' : ' OVER (' . ltrim($orderBy($read)) . ' ROWS BETWEEN UNBOUNDED PRECEDING AND UNBOUNDED FOLLOWING)';

        return "(SELECT COALESCE((SELECT JSON_ARRAYAGG(j.v)$all FROM JSON_TABLE(w.t, '\$[*]' COLUMNS ($columns)) AS j WHERE "
            . ($nulls ? 'j.a IS NOT NULL' : 'j.a = 0') . ($keys === [] ? '' : ' LIMIT 1') . '), CASE WHEN w.n > 0 THEN JSON_ARRAY() END)' . " FROM $rows)";
    }

    public static function object(string $key, string $value, string $filter): string
    {
        return "(SELECT (SELECT JSON_OBJECTAGG(j.k, j.v) FROM JSON_TABLE(w.t, '\$[*]' COLUMNS (v JSON PATH '\$.v', k LONGTEXT PATH '\$.k')) AS j WHERE j.k IS NOT NULL) FROM "
            . self::rows("'v', $value, 'k', $key", $filter) . ')';
    }

    /** The rows of the group as one JSON array, t, and their number, n; a row the filter leaves out is null. */
    private static function rows(string $row, ?string $filter): string
    {
        $row = "JSON_OBJECT($row)";
        $row = $filter === null ? $row : "CASE WHEN $filter THEN $row END";

        return "(SELECT (SELECT JSON_ARRAYAGG($row)) AS t, (SELECT COUNT($row)) AS n) AS w";
    }
}
