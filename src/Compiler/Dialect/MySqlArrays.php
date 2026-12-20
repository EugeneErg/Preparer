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

    /** The type an element is read as by JSON_TABLE. */
    public static function element(SqlType $type, ?ColumnType $column = null): string
    {
        return match ($type) {
            SqlType::Integer => 'BIGINT',
            SqlType::Numeric => $column?->kind === TypeKind::Decimal ? sprintf('DECIMAL(%d, %d)', $column->precision, $column->scale) : 'DECIMAL(65, 30)',
            SqlType::Float => 'DOUBLE',
            SqlType::String => self::STRING,
            SqlType::Boolean => 'BOOLEAN',
            default => throw new \LogicException('An array of ' . $type->value . '.'),
        };
    }

    /** An element as a JSON value of its kind: a number by CAST, a boolean as true / false. */
    public static function json(string $value, SqlType $type, ?ColumnType $column = null): string
    {
        return match ($type) {
            SqlType::Integer => "CAST($value AS SIGNED)",
            SqlType::Numeric => 'CAST(' . $value . ' AS ' . self::element($type, $column) . ')',
            SqlType::Float => "CAST($value AS DOUBLE)",
            SqlType::Boolean => "CASE WHEN $value THEN CAST('true' AS JSON) WHEN NOT $value THEN CAST('false' AS JSON) END",
            default => $value,
        };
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
            Func::ArrayAt => '(SELECT CASE WHEN v.a IS NULL OR v.i IS NULL THEN NULL WHEN v.i BETWEEN 1 AND JSON_LENGTH(v.a) THEN (SELECT j.x FROM '
                . $table('v.a', 'j') . ' WHERE j.n = v.i) ELSE ' . $fail("CONCAT('array element error: ', v.i, ' of ', JSON_LENGTH(v.a))", $type === SqlType::Numeric ? $x : self::castName($type))
                . " END FROM (SELECT $a AS a, $b AS i) AS v)",
            Func::ArrayCount => "JSON_LENGTH($a)",
            Func::ArrayTrim => '(SELECT CASE WHEN v.a IS NULL OR v.i IS NULL THEN NULL WHEN v.i < 0 OR v.i > JSON_LENGTH(v.a) THEN '
                . $fail("CONCAT('array element error: trim ', v.i, ' of ', JSON_LENGTH(v.a))", 'JSON')
                . " WHEN v.i = JSON_LENGTH(v.a) THEN JSON_ARRAY() ELSE JSON_EXTRACT(v.a, CONCAT('\$[0 to ', JSON_LENGTH(v.a) - v.i - 1, ']')) END"
                . " FROM (SELECT $a AS a, $b AS i) AS v)",
            Func::ArrayWith => '(SELECT CASE WHEN v.a IS NULL OR v.i IS NULL OR v.i < 1 THEN '
                . $fail("CONCAT('null value in array target or array element error: ', COALESCE(v.i, 'NULL'))", 'JSON')
                . " WHEN v.i <= JSON_LENGTH(v.a) THEN JSON_SET(v.a, CONCAT('\$[', v.i - 1, ']'), v.x)"
                . " WHEN v.i = JSON_LENGTH(v.a) + 1 THEN JSON_ARRAY_APPEND(v.a, '\$', v.x)"
                . " ELSE JSON_ARRAY_APPEND(JSON_MERGE_PRESERVE(v.a, CAST(CONCAT('[', REPEAT('null,', v.i - JSON_LENGTH(v.a) - 2), 'null]') AS JSON)), '\$', v.x) END"
                . " FROM (SELECT $a AS a, $b AS i, " . self::json($args[2] ?? 'NULL', $type, $decimal) . ' AS x) AS v)',
            Func::ArrayConcat => "(SELECT CASE WHEN v.a IS NULL OR v.b IS NULL THEN NULL ELSE JSON_MERGE_PRESERVE(v.a, v.b) END FROM (SELECT $a AS a, $b AS b) AS v)",
            Func::ArrayEquals => '(SELECT CASE WHEN v.a IS NULL OR v.b IS NULL THEN NULL WHEN JSON_LENGTH(v.a) <> JSON_LENGTH(v.b) THEN FALSE'
                . ' ELSE (SELECT CASE WHEN SUM(p.x <> q.x) > 0 THEN FALSE WHEN SUM(p.x IS NULL OR q.x IS NULL) > 0 THEN NULL ELSE TRUE END FROM '
                . $table('v.a', 'p') . ' JOIN ' . $table('v.b', 'q') . " ON p.n = q.n) END FROM (SELECT $a AS a, $b AS b) AS v)",
            Func::ArrayLess, Func::ArrayLessOrEquals, Func::ArrayGreater, Func::ArrayGreaterOrEquals => self::ordered($fn, $a, $b, $table),
            Func::ArrayHas => "(SELECT CASE WHEN v.a IS NULL THEN NULL ELSE " . $has('v.a', 'v.y') . ' = 1 END FROM (SELECT ' . $a . ' AS a, '
                . ($type === SqlType::String ? $b : 'CAST(' . $b . ' AS ' . self::castName($type) . ')') . ' AS y) AS v)',
            Func::ArrayContains, Func::ArrayOverlaps => '(SELECT CASE WHEN v.a IS NULL OR v.b IS NULL THEN NULL ELSE (SELECT '
                . ($fn === Func::ArrayContains
                    ? 'CASE WHEN SUM(s.r = 0) > 0 THEN FALSE WHEN SUM(s.r IS NULL) > 0 THEN NULL ELSE TRUE END'
                    : 'CASE WHEN SUM(s.r = 1) > 0 THEN TRUE WHEN SUM(s.r IS NULL) > 0 THEN NULL ELSE FALSE END')
                . ' FROM (SELECT ' . $has('v.a', 'q.x') . ' AS r FROM ' . $table('v.b', 'q') . ") AS s) END FROM (SELECT $a AS a, $b AS b) AS v)",
            default => null,
        };
    }

    /** CAST(a AS T ARRAY): each element read as the old type, written as the new, in its order. */
    public static function cast(string $array, SqlType $from, ?ColumnType $fromDecimal, SqlType $to, ?ColumnType $toDecimal): string
    {
        $value = self::json(self::convert('j.x', $from, $to), $to, $toDecimal);

        return "(SELECT CASE WHEN v.a IS NULL THEN NULL ELSE COALESCE((SELECT JSON_ARRAYAGG($value) OVER (ORDER BY j.n ROWS BETWEEN UNBOUNDED PRECEDING AND UNBOUNDED FOLLOWING) FROM "
            . "JSON_TABLE(v.a, '\$[*]' COLUMNS (n FOR ORDINALITY, x " . self::element($from, $fromDecimal) . " PATH '\$' ERROR ON ERROR)) AS j LIMIT 1), JSON_ARRAY()) END FROM (SELECT $array AS a) AS v)";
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
    private static function ordered(Func $fn, string $a, string $b, \Closure $table): string
    {
        [$op, $strict] = PostgresArrays::operators($fn);

        return '(SELECT CASE WHEN v.a IS NULL OR v.b IS NULL THEN NULL'
            . " WHEN v.k IS NULL THEN JSON_LENGTH(v.a) $op JSON_LENGTH(v.b)"
            . " WHEN v.x IS NULL OR v.y IS NULL THEN NULL ELSE v.x $strict v.y END"
            . ' FROM (SELECT w.a, w.b, w.k, (SELECT p.x FROM ' . $table('w.a', 'p') . ' WHERE p.n = w.k) AS x,'
            . ' (SELECT q.x FROM ' . $table('w.b', 'q') . ' WHERE q.n = w.k) AS y'
            . ' FROM (SELECT u.a, u.b, (SELECT MIN(p.n) FROM ' . $table('u.a', 'p') . ' JOIN ' . $table('u.b', 'q')
            . " ON p.n = q.n WHERE NOT (p.x = q.x) OR p.x IS NULL OR q.x IS NULL) AS k FROM (SELECT $a AS a, $b AS b) AS u) AS w) AS v)";
    }

    /**
     * The key arrays are sorted by. MySQL does not sort JSON arrays (it warns and sorts as it can), so
     * each element is written as text that sorts as the element does, one after another: a mark (1 — a
     * value, 2 — NULL, which is greater), then an integer as 16 hex digits offset to be positive, a decimal
     * as a sign and its digits at a fixed place, a string as its weight in our collation and a space,
     * a boolean as 0 or 1. The shorter array is a prefix of the longer: it comes first. A float has no
     * such text here.
     */
    public static function sort(string $array, ArrayOf $of): string
    {
        $type = $of->elementType();
        $value = match ($type) {
            SqlType::Integer => "LPAD(HEX(CAST(j.x AS SIGNED) ^ 0x8000000000000000), 16, '0')",
            SqlType::Numeric => "CONCAT(IF(j.x < 0, '0', '1'), LPAD(CAST(IF(j.x < 0, CAST('100000000000000000000000000000000000' AS DECIMAL(65, 30)) + j.x, j.x) AS DECIMAL(65, 30)), 66, '0'))",
            SqlType::String => "CONCAT(HEX(WEIGHT_STRING(j.x)), ' ')",
            SqlType::Boolean => "IF(j.x, '1', '0')",
            default => throw new \EugeneErg\Preparer\Exception\PlacementException(
                \EugeneErg\Preparer\Exception\PlacementError::FeatureNotSupported,
                'Sorting by an array of floats in MySQL (docs/arrays.md).',
            ),
        };
        $element = $type === SqlType::Numeric ? 'DECIMAL(65, 30)' : self::element($type, $of->element);

        return "(SELECT CASE WHEN v.a IS NULL THEN NULL ELSE CAST(COALESCE((SELECT GROUP_CONCAT(CASE WHEN j.x IS NULL THEN '2' ELSE CONCAT('1', $value) END"
            . " ORDER BY j.n SEPARATOR '') FROM JSON_TABLE(v.a, '\$[*]' COLUMNS (n FOR ORDINALITY, x $element PATH '\$' ERROR ON ERROR)) AS j), '') AS BINARY) END"
            . " FROM (SELECT $array AS a) AS v)";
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
        if (count($arrays) === 1) {
            return 'JSON_TABLE(' . $arrays[0] . ", '\$[*]' COLUMNS ($ordinality FOR ORDINALITY, " . $values[0] . ' '
                . self::element($of[0]->elementType(), $of[0]->element) . " PATH '\$' ERROR ON ERROR)) AS $alias";
        }

        $lengths = array_map(static fn (int $i): string => "COALESCE(JSON_LENGTH(w.a$i), 0)", array_keys($arrays));
        $longest = 'CASE ' . implode(' ', array_map(
            static fn (int $i): string => 'WHEN ' . $lengths[$i] . ' = GREATEST(' . implode(', ', $lengths) . ") THEN w.a$i",
            array_keys($arrays),
        )) . ' END';
        $joins = implode(' ', array_map(
            static fn (int $i): string => "LEFT JOIN JSON_TABLE(w.a$i, '\$[*]' COLUMNS (n FOR ORDINALITY, x " . self::element($of[$i]->elementType(), $of[$i]->element)
                . " PATH '\$' ERROR ON ERROR)) AS j$i ON j$i.n = k.n",
            array_keys($arrays),
        ));
        $columns = implode(', ', array_map(static fn (int $i): string => "j$i.x AS " . $values[$i], array_keys($arrays)));
        $inputs = implode(', ', array_map(static fn (int $i): string => $arrays[$i] . " AS a$i", array_keys($arrays)));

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
        $text = match ($type) {
            SqlType::Integer, SqlType::Float => "CAST($value AS CHAR)",
            SqlType::Boolean => "CASE WHEN $value THEN 'true' WHEN NOT $value THEN 'false' END",
            default => "JSON_QUOTE(CAST($value AS CHAR))",
        };
        $text = "COALESCE($text, 'null')";
        $text = $filter === null ? $text : "CASE WHEN $filter THEN $text END";
        $json = "CAST(CONCAT('[', GROUP_CONCAT(" . ($distinct ? 'DISTINCT ' : '') . $text . ($order === [] ? '' : ' ORDER BY ' . implode(', ', $order)) . " SEPARATOR ','), ']') AS JSON)";

        if ($type !== SqlType::Numeric) {
            return $json;
        }

        return '(SELECT JSON_ARRAYAGG(CAST(j.x AS ' . self::element($type, $of->element) . ')) OVER (ORDER BY j.n ROWS BETWEEN UNBOUNDED PRECEDING AND UNBOUNDED FOLLOWING)'
            . " FROM (SELECT $json AS t) AS w, JSON_TABLE(w.t, '\$[*]' COLUMNS (n FOR ORDINALITY, x " . self::STRING . " PATH '\$')) AS j LIMIT 1)";
    }

    /**
     * The JSON schema of a column of this array type, for its CHECK: the elements' kind and limits, the
     * most elements; the element's own type in $comment, so that the column is read back as it was made.
     */
    public static function schema(ColumnType $type): string
    {
        $element = $type->element ?? throw new \LogicException('An array without elements.');
        $items = match ($element->kind) {
            TypeKind::Integer => ['type' => ['integer', 'null'], 'minimum' => $element->range()[0], 'maximum' => $element->range()[1]],
            TypeKind::Decimal, TypeKind::Float => ['type' => ['number', 'null']],
            TypeKind::Boolean => ['type' => ['boolean', 'null']],
            default => ['type' => ['string', 'null']] + ($element->length === null ? [] : ['maxLength' => $element->length]),
        };
        $schema = ['type' => 'array', '$comment' => self::name($element), 'items' => $items] + ($type->length === null ? [] : ['maxItems' => $type->length]);

        return (string) json_encode($schema, JSON_UNESCAPED_SLASHES);
    }

    /** The array type a schema of ours describes; null when it is not one. */
    public static function fromSchema(string $schema): ?ColumnType
    {
        $data = json_decode($schema, true);

        if (!is_array($data) || ($data['type'] ?? null) !== 'array' || !is_string($data['$comment'] ?? null)) {
            return null;
        }

        $name = $data['$comment'];
        $element = match (true) {
            $name === 'smallint' => ColumnType::smallInt(),
            $name === 'integer' => ColumnType::integer(),
            $name === 'bigint' => ColumnType::bigInt(),
            $name === 'real' => ColumnType::real(),
            $name === 'double' => ColumnType::double(),
            $name === 'boolean' => ColumnType::boolean(),
            $name === 'text' => ColumnType::text(),
            preg_match('/^decimal\((\d+),(\d+)\)$/', $name, $m) === 1 => ColumnType::decimal((int) $m[1], (int) $m[2]),
            preg_match('/^varchar\((\d+)\)$/', $name, $m) === 1 => ColumnType::varchar((int) $m[1]),
            default => null,
        };
        $max = $data['maxItems'] ?? null;

        return $element === null ? null : ColumnType::array($element, is_int($max) ? $max : null);
    }

    private static function name(ColumnType $element): string
    {
        return match ($element->kind) {
            TypeKind::Integer => [2 => 'smallint', 4 => 'integer', 8 => 'bigint'][(int) $element->bytes],
            TypeKind::Decimal => sprintf('decimal(%d,%d)', $element->precision, $element->scale),
            TypeKind::Float => $element->bytes === 4 ? 'real' : 'double',
            TypeKind::Boolean => 'boolean',
            default => $element->length === null ? 'text' : sprintf('varchar(%d)', $element->length),
        };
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
