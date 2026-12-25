<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Literal;

/**
 * JSON by a path: JSON_VALUE, JSON_EXISTS, JSON_QUERY.
 *
 * @internal
 */
final class PostgresJson
{
    /**
     * #- of PostgreSQL by the way of ->: a number is an index only, a text a name only, and below 0 is nothing.
     *
     * @param string $around the JSON the last step is in
     * @param list<string> $steps
     * @param list<SqlType> $types a number is an index
     */
    public static function remove(string $json, string $around, array $steps, array $types): string
    {
        $last = count($steps) - 1;
        $index = $types[$last] === SqlType::Integer;
        $there = "jsonb_typeof($around) = '" . ($index ? 'array' : 'object') . "' AND " . ($index ? "CAST($steps[$last] AS bigint) >= 0" : "CAST($steps[$last] AS text) IS NOT NULL");

        return "CASE WHEN jsonb_typeof($json) <> '" . ($types[0] === SqlType::Integer ? 'array' : 'object') . "' THEN CAST('nothing is removed so from JSON that is ' || jsonb_typeof($json) AS jsonb)"
            . " WHEN $there THEN $json #- ARRAY[" . implode(', ', array_map(static fn (string $s): string => "CAST($s AS text)", $steps)) . "] ELSE $json END";
    }

    /**
     * JSON with some of it set (JsonPatch): || and jsonb_set, which alone would pass over what is not there or is of another
     * kind, and make NULL of all by a key that is NULL.
     *
     * @param string $json where the tree is, read many times
     * @param list<array{string, Expression, mixed}> $tree
     */
    public static function set(string $json, array $tree): string
    {
        $fail = static fn (string $message): string => 'to_jsonb(' . PostgresArrays::failure("$message || COALESCE(jsonb_typeof($json), 'nothing')") . ')';
        $value = static fn (mixed $under, string $at): string => is_array($under) ? self::set($at, $under) : "(jsonb_build_array($under) -> 0)"; // @phpstan-ignore argument.type (as the tree is)

        if ($tree[0][1]->sqlType() !== SqlType::Integer) {
            $null = $tree[0][1] instanceof Literal ? '' : "WHEN {$tree[0][0]} IS NULL THEN " . $fail("'a name is NULL, set in JSON that is '");
            $object = "CASE $null WHEN COALESCE(jsonb_typeof($json), 'null') = 'null' THEN CAST('{}' AS jsonb) WHEN jsonb_typeof($json) = 'object' THEN $json ELSE "
                . $fail("'a member is set in JSON that is '") . ' END';

            foreach (array_chunk($tree, 50) as $some) {
                $object .= ' || jsonb_build_object(' . implode(', ', array_map(
                    static fn (array $node): string => "CAST($node[0] AS text), " . $value($node[2], "($json -> CAST($node[0] AS text))"),
                    $some,
                )) . ')';
            }

            return "($object)";
        }

        $count = "CASE WHEN jsonb_typeof($json) = 'array' THEN jsonb_array_length($json) ELSE 0 END";
        $list = "CASE WHEN jsonb_typeof($json) = 'array'" . implode('', array_map(static fn (array $node): string => " AND $node[0] BETWEEN 1 AND $count", $tree)) . " THEN $json ELSE to_jsonb("
            . PostgresArrays::failure("'there is no element ' || " . self::numbers($tree) . " || ' of ' || $count || ' in JSON that is ' || COALESCE(jsonb_typeof($json), 'nothing')") . ') END';

        foreach ($tree as [$key, , $under]) {
            $list = "jsonb_set($list, ARRAY[CAST($key - 1 AS text)], " . $value($under, "($json -> CAST($key - 1 AS integer))") . ')';
        }

        return $list;
    }

    /** @param list<array{string, Expression, mixed}> $tree */
    private static function numbers(array $tree): string
    {
        return implode(" || ', ' || ", array_map(static fn (array $node): string => "COALESCE(CAST($node[0] AS text), 'NULL')", $tree));
    }

    /**
     * The items the path finds, as a jsonb array: jsonpath of PostgreSQL is the standard's. Steps come as
     * parameters, so the path is put together in SQL; silent — errors of a strict path give no items.
     *
     */
    public static function jsonItems(string $json, JsonSteps $steps, bool $strict, bool $silent): string
    {
        $path = "'" . ($strict ? 'strict' : 'lax') . " \$'" . implode('', array_map(
            static fn (string $step, ?SqlType $type): string => match ($type) {
                null => " || '[*]'",
                SqlType::Integer => " || '[' || CAST($step AS integer) || ']'",
                default => " || '.' || CAST(to_json(CAST($step AS text)) AS text)",
            },
            $steps->steps,
            $steps->types,
        ));

        return "jsonb_path_query_array($json, CAST($path AS jsonpath)" . ($silent ? ", '{}', true)" : ')');
    }

    /**
     * JSON_QUERY: the items of the path, one or wrapped (JsonWrapper); none — NULL.
     *
     * @param array{strict: bool, wrapper?: string, null?: bool} $option
     */
    public static function jsonQuery(string $json, JsonSteps $steps, array $option): string
    {
        $null = (bool) ($option['null'] ?? false);
        $items = 'json.items';
        $count = "jsonb_array_length($items)";
        $item = "($items -> 0)";

        return "(SELECT CASE WHEN $count IS NULL OR $count = 0 THEN NULL " . match ($option['wrapper'] ?? 'without') {
            'unconditional' => "ELSE $items",
            'conditional' => "WHEN $count = 1 AND jsonb_typeof($item) IN ('object', 'array') THEN $item ELSE $items",
            default => "WHEN $count > 1 THEN " . ($null ? 'NULL' : "to_jsonb(CAST('JSON_QUERY: ' || $count || ' items, one expected: a wrapper puts them in an array' AS numeric))") . " ELSE $item",
        } . ' END FROM (SELECT ' . self::jsonItems($json, $steps, $option['strict'], $null) . ' AS items) AS json)';
    }

    /**
     * JSON_VALUE: one scalar, converted as the standard casts it; anything else fails, or is NULL ON ERROR.
     * A subquery reads the items once; each reason to fail reads the value, so it is not folded ahead of its WHEN.
     *
     * @param array{strict: bool, each?: list<int>, type?: string, null?: bool} $option
     */
    public static function jsonValue(string $json, JsonSteps $steps, array $option): string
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
            . " ELSE $scalar END FROM (SELECT " . self::jsonItems($json, $steps, $option['strict'], $null) . ' AS items) AS json)';
    }

    /**
     * JSON_EXISTS, FALSE ON ERROR; NULL for NULL.
     *
     * @param array{strict: bool, each?: list<int>} $option
     */
    public static function jsonExists(string $json, JsonSteps $steps, array $option): string
    {
        return "jsonb_array_length(" . self::jsonItems($json, $steps, $option['strict'], true) . ') > 0';
    }

    /** @return array{strict: bool, each?: list<int>, type?: string, null?: bool, wrapper?: string} */
    public static function jsonOption(?string $option): array
    {
        /** @var array{strict: bool, each?: list<int>, type?: string, null?: bool, wrapper?: string} */
        return json_decode((string) $option, true, flags: JSON_THROW_ON_ERROR);
    }

    /** A decimal's text without the zeros after the point: 18.500 is 18.5, 18.000 is 18. */
    public static function trimmed(string $text): string
    {
        return "CASE WHEN $text LIKE '%.%' THEN rtrim(rtrim($text, '0'), '.') ELSE $text END";
    }
}
