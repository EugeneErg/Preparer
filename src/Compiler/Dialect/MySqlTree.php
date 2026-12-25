<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;

/**
 * CYCLE and SEARCH of a recursive query, which MySQL has not. The way to a row is a JSON array of the keys of the rows
 * passed. An order is a text that sorts as the keys do, one after another: the key of a parent begins the keys of its
 * children. It is kept as JSON too: a text would be cut to the length it has in the first rows.
 *
 * @internal
 */
final class MySqlTree
{
    /** @param list<string> $keys values as they are in JSON */
    public static function row(array $keys): string
    {
        return 'JSON_ARRAY(' . implode(', ', $keys) . ')';
    }

    public static function path(string $row, ?string $before): string
    {
        return $before === null ? "JSON_ARRAY($row)" : "JSON_ARRAY_APPEND($before, '\$', $row)";
    }

    public static function passed(string $row, string $path): string
    {
        return "$row MEMBER OF ($path)";
    }

    /** @param list<string> $keys */
    public static function depth(array $keys, ?string $before): string
    {
        return self::kept([...$before === null ? [] : ["JSON_UNQUOTE($before)"], ...$keys]);
    }

    /** @param list<string> $keys */
    public static function level(string $level, array $keys): string
    {
        return self::kept(["LPAD($level, 10, '0')", ...$keys]);
    }

    public static function sort(string $order): string
    {
        return "CAST(JSON_UNQUOTE($order) AS BINARY)";
    }

    /** @param list<string> $texts */
    private static function kept(array $texts): string
    {
        return 'CAST(JSON_QUOTE(' . (count($texts) === 1 ? $texts[0] : 'CONCAT(' . implode(', ', $texts) . ')') . ') AS JSON)';
    }

    /**
     * A value as a text that sorts as it does: a mark (1 — a value, 2 — NULL, which is greater), then a whole number as
     * 16 hex digits, a decimal as a sign and its digits at a fixed place, a text as its weight in its collation, a date
     * as it is written. What is not known by its type is asked of the database.
     */
    public static function key(string $value, SqlType $type): string
    {
        $number = "CONCAT(IF(k.x < 0, '0', '1'), LPAD(CAST(IF(k.x < 0, CAST('99999999999999999999999999999999999' AS DECIMAL(65, 30)) + k.x, k.x) AS DECIMAL(65, 30)), 66, '0'))";
        $text = "CONCAT(HEX(WEIGHT_STRING(k.x)), ' ')";
        $kind = "JSON_TYPE(JSON_EXTRACT(JSON_ARRAY(k.x), '\$[0]'))";
        $key = match ($type) {
            SqlType::Integer, SqlType::Months, SqlType::Duration => "LPAD(HEX(CAST(k.x AS SIGNED) ^ 0x8000000000000000), 16, '0')",
            SqlType::Numeric, SqlType::Interval => $number,
            SqlType::String, SqlType::Array => $text,
            SqlType::Boolean => "IF(k.x, '1', '0')",
            SqlType::Float => throw new PlacementException(PlacementError::FeatureNotSupported, 'The order of a tree by a float in MySQL: name a numeric column, CAST(x AS numeric).'),
            default => "CASE WHEN $kind IN ('INTEGER', 'UNSIGNED INTEGER', 'DECIMAL', 'DOUBLE') THEN $number"
                . " WHEN $kind IN ('STRING', 'BLOB') THEN $text ELSE CONCAT(CAST(k.x AS CHAR), ' ') END",
        };

        return "(SELECT CASE WHEN k.x IS NULL THEN '2' ELSE CONCAT('1', $key) END FROM (SELECT $value AS x) AS k)";
    }
}
