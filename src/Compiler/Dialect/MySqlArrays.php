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
            Func::ArrayConcat => "(SELECT CASE WHEN v.a IS NULL OR v.b IS NULL THEN NULL ELSE JSON_MERGE_PRESERVE(v.a, v.b) END FROM (SELECT $a AS a, $b AS b) AS v)",
            Func::ArrayEquals => '(SELECT CASE WHEN v.a IS NULL OR v.b IS NULL THEN NULL WHEN JSON_LENGTH(v.a) <> JSON_LENGTH(v.b) THEN FALSE'
                . ' ELSE (SELECT CASE WHEN SUM(p.x <> q.x) > 0 THEN FALSE WHEN SUM(p.x IS NULL OR q.x IS NULL) > 0 THEN NULL ELSE TRUE END FROM '
                . $table('v.a', 'p') . ' JOIN ' . $table('v.b', 'q') . " ON p.n = q.n) END FROM (SELECT $a AS a, $b AS b) AS v)",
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
