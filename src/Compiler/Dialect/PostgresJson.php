<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\SqlType;

/**
 * JSON by a path: JSON_VALUE, JSON_EXISTS, JSON_QUERY.
 *
 * @internal
 */
final class PostgresJson
{
    /**
     * The items the path finds, as a jsonb array: jsonpath of PostgreSQL is the standard's. Steps come as
     * parameters, so the path is put together in SQL; silent — errors of a strict path give no items.
     *
     * @param list<string> $steps
     * @param list<SqlType> $types
     */
    public static function jsonItems(string $json, array $steps, array $types, bool $strict, bool $silent): string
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
    public static function jsonQuery(string $json, array $steps, array $types, array $option): string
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
    public static function jsonValue(string $json, array $steps, array $types, array $option): string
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
            . " WHEN 'string' THEN CASE WHEN $text ~ '" . Texts::JSON_NUMBER . "' THEN ROUND(CAST($text AS numeric), 30) END END";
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
    public static function jsonExists(string $json, array $steps, array $types, array $option): string
    {
        return "jsonb_array_length(" . self::jsonItems($json, $steps, $types, $option['strict'], true) . ') > 0';
    }

    /** @return array{strict: bool, type?: string, null?: bool, wrapper?: string} */
    public static function jsonOption(?string $option): array
    {
        /** @var array{strict: bool, type?: string, null?: bool, wrapper?: string} */
        return json_decode((string) $option, true, flags: JSON_THROW_ON_ERROR);
    }

    /** A decimal's text without the zeros after the point: 18.500 is 18.5, 18.000 is 18. */
    public static function trimmed(string $text): string
    {
        return "CASE WHEN $text LIKE '%.%' THEN rtrim(rtrim($text, '0'), '.') ELSE $text END";
    }
}
