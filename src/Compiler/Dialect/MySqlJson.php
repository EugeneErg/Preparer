<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\JsonShape;
use EugeneErg\Preparer\Expression\Literal;

/**
 * JSON by a path: JSON_VALUE, JSON_EXISTS, JSON_QUERY.
 *
 * @internal
 */
final class MySqlJson
{
    /** JSON_TYPE as PostgreSQL's jsonb_typeof names it: INTEGER, DOUBLE, DECIMAL are 'number'. */
    public static function jsonKind(string $json): string
    {
        return "CASE JSON_TYPE($json) WHEN 'OBJECT' THEN 'object' WHEN 'ARRAY' THEN 'array' WHEN 'STRING' THEN 'string'"
            . " WHEN 'BOOLEAN' THEN 'boolean' WHEN 'NULL' THEN 'null' WHEN 'INTEGER' THEN 'number' WHEN 'UNSIGNED INTEGER' THEN 'number'"
            . " WHEN 'DOUBLE' THEN 'number' WHEN 'DECIMAL' THEN 'number' ELSE LOWER(JSON_TYPE($json)) END";
    }

    /**
     * Members that are null taken away at any depth. JSON_MERGE_PATCH() with nothing does it in objects, but not in objects of a
     * list: those are cut out of the text, string by string, that nothing is found inside of one. A number MySQL would not read
     * back from the text as it was, 1.50, fails.
     */
    public static function stripNulls(string $json): string
    {
        $text = "CAST($json AS CHAR)";
        $left = "JSON_MERGE_PATCH(JSON_OBJECT(), $json)";
        $string = '"[^"\\\\\\\\]*+(?:\\\\\\\\.[^"\\\\\\\\]*+)*+"';
        $cut = "REGEXP_REPLACE(REGEXP_REPLACE($text, '$string: null(?:, )?|($string)', '\$1', 1, 0, 'c'), '($string)|, (?=\\\\})', '\$1', 1, 0, 'c')";

        return "CASE WHEN $json IS NULL THEN NULL WHEN LOCATE(': null', $text) = 0 THEN $json"
            . " WHEN JSON_TYPE($json) = 'OBJECT' AND LOCATE(': null', CAST($left AS CHAR)) = 0 THEN $left"
            . " WHEN BINARY CAST(CAST($text AS JSON) AS CHAR) = BINARY $text THEN CAST($cut AS JSON)"
            . ' ELSE ' . MySqlRefusal::when("CONCAT('a number would lose its digits: ', LEFT($text, 50))", 'JSON') . ' END';
    }

    /** What is asked of JSON of one kind: of another PostgreSQL fails, MySQL answers something. */
    public static function ofKind(string $json, string $kind, string $answer, string $type, string $what): string
    {
        return "CASE WHEN $json IS NULL THEN NULL WHEN JSON_TYPE($json) = '$kind' THEN $answer ELSE "
            . MySqlRefusal::when("CONCAT('$what of JSON that is ', LOWER(JSON_TYPE($json)))", $type) . ' END';
    }

    /**
     * @param string $around the JSON the last step is in
     * @param list<string> $steps
     * @param list<SqlType> $types a number is an index
     */
    public static function remove(string $json, string $around, array $steps, array $types): string
    {
        $path = [];

        foreach ($steps as $i => $step) {
            array_push($path, ...($types[$i] === SqlType::Integer ? ["'['", $step, "']'"] : ["'.'", "JSON_QUOTE($step)"]));
        }

        $last = count($steps) - 1;
        $index = $types[$last] === SqlType::Integer;
        $there = "JSON_TYPE($around) = '" . ($index ? 'ARRAY' : 'OBJECT') . "' AND $steps[$last] " . ($index ? '>= 0' : 'IS NOT NULL');

        return "CASE WHEN JSON_TYPE($json) <> '" . ($types[0] === SqlType::Integer ? 'ARRAY' : 'OBJECT') . "' THEN "
            . MySqlRefusal::when("CONCAT('nothing is removed so from JSON that is ', LOWER(JSON_TYPE($json)))", 'JSON')
            . " WHEN $there THEN JSON_REMOVE($json, CONCAT('$', " . implode(', ', $path) . ")) ELSE $json END";
    }

    /**
     * jsonb || jsonb of PostgreSQL: the members of two objects, the second's instead of the first's; else two arrays one
     * after another, what is not an array as an array of it. Of MySQL's own, JSON_MERGE_PATCH goes into the members and
     * drops those that are null, JSON_MERGE_PRESERVE makes arrays of members of one name.
     */
    public static function merge(string $first, string $second): string
    {
        $list = static fn (string $json): string => "CASE WHEN JSON_TYPE($json) = 'ARRAY' THEN $json ELSE JSON_ARRAY($json) END";
        $path = "CONCAT('\$.', CAST(k.name AS CHAR))"; // JSON's text of a name is quoted as a path needs it

        return "(SELECT CASE WHEN m.a IS NULL OR m.b IS NULL THEN NULL WHEN JSON_TYPE(m.a) = 'OBJECT' AND JSON_TYPE(m.b) = 'OBJECT' THEN COALESCE("
            . "(SELECT JSON_OBJECTAGG(JSON_UNQUOTE(k.name), CASE WHEN JSON_CONTAINS_PATH(m.b, 'one', $path) THEN JSON_EXTRACT(m.b, $path) ELSE JSON_EXTRACT(m.a, $path) END)"
            . " FROM JSON_TABLE(JSON_MERGE_PRESERVE(JSON_KEYS(m.a), JSON_KEYS(m.b)), '\$[*]' COLUMNS (name JSON PATH '\$')) AS k), JSON_OBJECT())"
            . ' ELSE JSON_MERGE_PRESERVE(' . $list('m.a') . ', ' . $list('m.b') . ") END FROM (SELECT $first AS a, $second AS b) AS m)";
    }

    /**
     * json @> json of PostgreSQL. JSON_CONTAINS finds more: 1 in [[1]], {"a": 1} in {"a": [1]} and in [{"a": 1}] — so the
     * kinds are looked at on every step, and a single value is looked for by MEMBER OF, which takes a list for its elements only.
     *
     * @param string $json where it is looked for, read many times
     * @param string $what what is, all of it
     * @param array{string, array<mixed>} $shape of the part at $path
     * @param \Closure(string): string $literal
     */
    public static function contains(string $json, string $what, array $shape, \Closure $literal, string $path = '$', int $depth = 0, bool $element = false): string
    {
        [$kind, $parts] = $shape;
        $all = [];

        if ($kind === JsonShape::VALUE) {
            $part = $path === '$' ? $what : "JSON_EXTRACT($what, " . $literal($path) . ')';

            // only the JSON itself, a list, is asked for its element so: [1, 2] @> 1
            return ($path === '$' || $element ? '' : "JSON_TYPE($json) <> 'ARRAY' AND ") . "$part MEMBER OF ($json)";
        }

        foreach ($parts as $name => $part) {
            /** @var array{string, array<mixed>} $part */
            if ($kind === JsonShape::OBJECT) {
                $step = '.' . json_encode((string) $name, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $all[] = self::contains("JSON_EXTRACT($json, " . $literal('$' . $step) . ')', $what, $part, $literal, $path . $step, $depth);
            } elseif ($part[0] === JsonShape::VALUE) {
                $all[] = self::contains($json, $what, $part, $literal, $path . "[$name]", $depth, element: true);
            } else {
                // counted, not EXISTS: MySQL makes joins of those inside one another, and loses that one reads the other
                $all[] = "0 < (SELECT COUNT(*) FROM JSON_TABLE($json, '$[*]' COLUMNS (v JSON PATH '$')) AS e$depth WHERE "
                    . self::contains("e$depth.v", $what, $part, $literal, $path . "[$name]", $depth + 1) . ')';
            }
        }

        return implode(' AND ', ["JSON_TYPE($json) = '" . ($kind === JsonShape::OBJECT ? 'OBJECT' : 'ARRAY') . "'", ...$all]);
    }

    /**
     * JSON with some of it set (JsonPatch): JSON_SET, which alone would pass over what is not there or is of another kind, take
     * one value for a list of it, and make NULL of all by a key that is NULL.
     *
     * @param string $json the whole, read many times
     * @param string $path where the tree is in it, a text
     * @param list<array{string, Expression, mixed}> $tree
     */
    public static function set(string $json, string $path, array $tree): string
    {
        $here = $path === "'\$'" ? $json : "JSON_EXTRACT($json, $path)";
        $kind = "COALESCE(LOWER(JSON_TYPE($here)), 'nothing')";
        $list = $tree[0][1]->sqlType() === SqlType::Integer;
        $step = static fn (string $key): string => $list ? "'[', CAST($key - 1 AS CHAR), ']'" : "'.', JSON_QUOTE($key)";
        $set = '';

        foreach ($tree as [$key, , $under]) {
            $set .= ", CONCAT('\$', " . $step($key) . '), ' . (is_array($under)
                ? self::set($json, "CONCAT($path, " . $step($key) . ')', $under) // @phpstan-ignore argument.type (as the tree is)
                : "JSON_EXTRACT(JSON_ARRAY($under), '\$[0]')");
        }

        if ($list) {
            $within = implode('', array_map(static fn (array $node): string => " AND $node[0] BETWEEN 1 AND JSON_LENGTH($here)", $tree));
            $numbers = implode(", ', ', ", array_map(static fn (array $node): string => "COALESCE($node[0], 'NULL')", $tree));

            return "JSON_SET(CASE WHEN JSON_TYPE($here) = 'ARRAY'$within THEN $here ELSE "
                . MySqlRefusal::fail("CONCAT('there is no element ', $numbers, ' of ', CASE WHEN JSON_TYPE($here) = 'ARRAY' THEN JSON_LENGTH($here) ELSE 0 END, ' in JSON that is ', $kind)", 'JSON') . " END$set)";
        }

        $null = $tree[0][1] instanceof Literal ? '' : "WHEN {$tree[0][0]} IS NULL THEN " . MySqlRefusal::fail("CONCAT('a name is NULL, set in JSON that is ', $kind)", 'JSON');

        return "JSON_SET(CASE $null WHEN COALESCE(JSON_TYPE($here), 'NULL') = 'NULL' THEN JSON_OBJECT() WHEN JSON_TYPE($here) = 'OBJECT' THEN $here ELSE "
            . MySqlRefusal::fail("CONCAT('a member is set in JSON that is ', $kind)", 'JSON') . " END$set)";
    }

    /**
     * (json)::numeric / ::boolean of PostgreSQL: the value of that kind; any other, JSON null too, fails as there.
     * UUID_TO_BIN of the reason fails with the reason in its text: MySQL has no other way to fail inside an expression.
     */
    public static function jsonCast(string $json, string $kind, string $value, string $name, string $type): string
    {
        $types = $kind === 'number' ? "'INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL'" : "'BOOLEAN'";

        return "CASE WHEN $json IS NULL THEN NULL WHEN JSON_TYPE($json) IN ($types) THEN $value ELSE "
            . MySqlRefusal::fail("CONCAT('cannot cast jsonb ', " . self::jsonKind($json) . ", ' to type $name')", $type) . ' END';
    }

    /**
     * The items a lax path finds, as a JSON array, as the standard reads it: a member of an array is the member
     * of each of its elements, an element of what is not an array is [0] of it. MySQL's [*] does the first,
     * its own wrapping of [0] the second. A strict path is refused (E15): MySQL cannot tell its errors.
     *
     */
    public static function jsonItems(string $json, JsonSteps $steps, bool $strict): string
    {
        if ($strict) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'A strict JSON path is not read in MySQL: its errors are not told apart.');
        }

        $items = "JSON_ARRAY($json)";

        foreach ($steps->steps as $i => $step) {
            $items = match ($steps->types[$i]) {
                // a range takes what is not an array as an array of it, [*] would not
                null => "COALESCE(JSON_EXTRACT($items, '\$[*][0 to last]'), JSON_ARRAY())",
                SqlType::Integer => "COALESCE(JSON_EXTRACT($items, CONCAT('\$[*][', $step, ']')), JSON_ARRAY())",
                default => "COALESCE(JSON_EXTRACT($items, CONCAT('\$[*].', JSON_QUOTE($step)), CONCAT('\$[*][*].', JSON_QUOTE($step))), JSON_ARRAY())",
            };
        }

        return $items;
    }

    /**
     * JSON_VALUE: one scalar, converted as the standard casts it; anything else fails, or is NULL ON ERROR.
     *
     * @param array{strict: bool, each?: list<int>, type?: string, null?: bool} $option
     */
    public static function jsonValue(string $json, JsonSteps $steps, array $option): string
    {
        $type = SqlType::from((string) ($option['type'] ?? 'string'));
        $null = (bool) ($option['null'] ?? false);
        $items = 'json.items'; // computed once, in the subquery below
        $item = "JSON_EXTRACT($items, '\$[0]')";
        $kind = self::jsonKind($item);
        $text = "JSON_UNQUOTE($item)";
        $count = "JSON_LENGTH($items)";
        $sqlType = match ($type) {
            SqlType::Boolean => 'SIGNED',
            SqlType::String => 'CHAR',
            default => 'DECIMAL(65, 30)',
        };
        $fail = static fn (string $reason): string => $null ? 'NULL' : MySqlRefusal::fail($reason, $sqlType);
        $number = "CASE $kind WHEN 'number' THEN CAST($item AS DECIMAL(65, 30))"
            . " WHEN 'string' THEN CASE WHEN REGEXP_LIKE($text, '" . Texts::JSON_NUMBER . "') AND ABS(CAST($text AS DOUBLE)) < 1e35"
            . " THEN CAST($text AS DECIMAL(65, 30)) END END";
        $inRange = "CASE $kind WHEN 'number' THEN ABS(CAST($item AS DOUBLE)) < 1e35 ELSE TRUE END";
        $numeric = "CASE WHEN $inRange AND $number IS NOT NULL THEN $number ELSE " . $fail("CONCAT('JSON_VALUE: not a number in range: a ', $kind)") . ' END';
        $scalar = match ($type) {
            SqlType::Integer => "CAST(ROUND($numeric) AS SIGNED)",
            SqlType::Float => "CAST($numeric AS DOUBLE)",
            SqlType::Numeric => $numeric,
            SqlType::String => "CASE WHEN $kind <> 'number' THEN $text WHEN ABS(CAST($item AS DOUBLE)) < 1e35 THEN "
                . MySqlText::computed(self::trimmed("CAST(CAST($item AS DECIMAL(65, 30)) AS CHAR)")) . ' ELSE ' . $fail("CONCAT('JSON_VALUE: not a number in range: a ', $kind)") . ' END',
            default => "CASE WHEN $kind = 'boolean' THEN $item = CAST('true' AS JSON) WHEN $kind = 'string' AND LOWER(TRIM($text)) IN ('true', 'false')"
                . " THEN LOWER(TRIM($text)) = 'true' ELSE " . $fail("CONCAT('JSON_VALUE: a ', $kind, ' is not a boolean')") . ' END',
        };

        return "(SELECT CASE WHEN json.missing OR $count = 0 OR $kind = 'null' THEN NULL"
            . " WHEN $count > 1 THEN " . $fail("CONCAT('JSON_VALUE: ', $count, ' items, one expected')")
            . " WHEN $kind IN ('object', 'array') THEN " . $fail("CONCAT('JSON_VALUE: an ', $kind, ' is not a scalar')")
            . " ELSE $scalar END FROM (SELECT (SELECT $json IS NULL) AS missing, (SELECT " . self::jsonItems($json, $steps, $option['strict']) . ') AS items) AS json)';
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
        $count = "JSON_LENGTH($items)";
        $item = "JSON_EXTRACT($items, '\$[0]')";

        return "(SELECT CASE WHEN json.missing OR $count = 0 THEN NULL " . match ($option['wrapper'] ?? 'without') {
            'unconditional' => "ELSE $items",
            'conditional' => "WHEN $count = 1 AND JSON_TYPE($item) IN ('OBJECT', 'ARRAY') THEN $item ELSE $items",
            default => "WHEN $count > 1 THEN " . ($null ? 'NULL' : MySqlRefusal::fail("CONCAT('JSON_QUERY: ', $count, ' items, one expected: a wrapper puts them in an array')", 'JSON')) . " ELSE $item",
        } . " END FROM (SELECT (SELECT $json IS NULL) AS missing, (SELECT " . self::jsonItems($json, $steps, $option['strict']) . ') AS items) AS json)';
    }

    /**
     * JSON_EXISTS, FALSE ON ERROR; NULL for NULL.
     *
     * @param array{strict: bool, each?: list<int>} $option
     */
    public static function jsonExists(string $json, JsonSteps $steps, array $option): string
    {
        return "CASE WHEN $json IS NULL THEN NULL ELSE JSON_LENGTH(" . self::jsonItems($json, $steps, $option['strict']) . ') > 0 END';
    }

    /** IS JSON of the standard: JSON_VALID, and the shape by JSON_TYPE. */
    public static function isJson(string $text, string $shape): string
    {
        $valid = "JSON_VALID($text)";

        return match ($shape) {
            'object' => "($valid AND JSON_TYPE($text) = 'OBJECT')",
            'array' => "($valid AND JSON_TYPE($text) = 'ARRAY')",
            'scalar' => "($valid AND JSON_TYPE($text) NOT IN ('OBJECT', 'ARRAY'))",
            default => $valid,
        };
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
        return "CASE WHEN $text LIKE '%.%' THEN TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM $text)) ELSE $text END";
    }
}
