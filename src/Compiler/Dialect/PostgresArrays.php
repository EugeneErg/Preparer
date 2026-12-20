<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\ArrayOf;

/**
 * Arrays in PostgreSQL (docs/arrays.md): its own T[], with the standard's meaning where it has another —
 * from 1 whatever the array's lower bound, a failure outside it, NULL where an element's NULL decides,
 * a failure on a matrix (an array of more dimensions read as one of one).
 *
 * @internal
 */
final class PostgresArrays
{
    /** The element type arrays are taken as in queries: one for each SqlType, so that any two meet. */
    public static function element(SqlType $type): string
    {
        return match ($type) {
            SqlType::Integer => 'bigint',
            SqlType::Numeric => 'numeric',
            SqlType::Float => 'double precision',
            SqlType::String => 'text',
            SqlType::Boolean => 'boolean',
            default => throw new \LogicException('An array of ' . $type->value . '.'),
        };
    }

    public static function type(ArrayOf $of): string
    {
        return self::element($of->elementType()) . '[]';
    }

    /** @param list<string> $elements */
    public static function value(array $elements, ArrayOf $of): string
    {
        $element = self::element($of->elementType());

        return $elements === []
            ? "CAST(ARRAY[] AS {$element}[])"
            : 'ARRAY[' . implode(', ', array_map(static fn (string $e): string => "CAST($e AS $element)", $elements)) . ']';
    }

    /** @param list<string> $args */
    public static function call(Func $fn, SqlType $type, array $args): ?string
    {
        $e = self::element($type);
        $a = $args[0] ?? 'NULL';
        $b = $args[1] ?? 'NULL';
        $array = "CAST($a AS {$e}[])";
        $other = "CAST($b AS {$e}[])";

        return match ($fn) {
            Func::ArrayAt => '(SELECT CASE WHEN v.a IS NULL OR v.i IS NULL THEN NULL'
                . ' WHEN v.i BETWEEN 1 AND cardinality(v.a) THEN v.a[array_lower(v.a, 1) + v.i - 1]'
                . " ELSE CAST(CAST('array element error: ' || v.i || ' of ' || cardinality(v.a) AS integer) AS $e) END"
                . ' FROM ' . self::once(['a' => $array, 'i' => "CAST($b AS bigint)"], $e, ['a']) . ')',
            Func::ArrayCount => '(SELECT cardinality(v.a) FROM ' . self::once(['a' => $array], $e, ['a']) . ')',
            Func::ArrayTrim => '(SELECT CASE WHEN v.a IS NULL OR v.i IS NULL THEN NULL'
                . " WHEN v.i < 0 OR v.i > cardinality(v.a) THEN ARRAY[CAST(CAST('array element error: trim ' || v.i || ' of ' || cardinality(v.a) AS integer) AS $e)]"
                . " WHEN v.i = cardinality(v.a) THEN CAST(ARRAY[] AS {$e}[])"
                . ' ELSE v.a[array_lower(v.a, 1) : array_lower(v.a, 1) + cardinality(v.a) - v.i - 1] END'
                . ' FROM ' . self::once(['a' => $array, 'i' => "CAST($b AS bigint)"], $e, ['a']) . ')',
            // NULL || an array is the array in PostgreSQL; NULL, as any operation on NULL, in the standard
            Func::ArrayConcat => '(SELECT CASE WHEN v.a IS NULL OR v.b IS NULL THEN NULL ELSE v.a || v.b END FROM '
                . self::once(['a' => $array, 'b' => $other], $e, ['a', 'b']) . ')',
            Func::ArrayCast => 'CAST(' . $array . ' AS ' . $e . '[])',
            Func::ArrayEquals => '(SELECT CASE WHEN v.a IS NULL OR v.b IS NULL THEN NULL WHEN cardinality(v.a) <> cardinality(v.b) THEN FALSE'
                . ' ELSE (SELECT CASE WHEN bool_or(u.x <> u.y) THEN FALSE WHEN bool_or(u.x IS NULL OR u.y IS NULL) THEN NULL ELSE TRUE END'
                . ' FROM unnest(v.a, v.b) AS u(x, y)) END FROM ' . self::once(['a' => $array, 'b' => $other], $e, ['a', 'b']) . ')',
            Func::ArrayHas => "(CAST($b AS $e) = ANY ($array))",
            Func::ArrayContains, Func::ArrayOverlaps => '(SELECT CASE WHEN v.a IS NULL OR v.b IS NULL THEN NULL ELSE (SELECT '
                . ($fn === Func::ArrayContains
                    ? 'CASE WHEN bool_or(s.r IS FALSE) THEN FALSE WHEN bool_or(s.r IS NULL) THEN NULL ELSE TRUE END'
                    : 'CASE WHEN bool_or(s.r) THEN TRUE WHEN bool_or(s.r IS NULL) THEN NULL ELSE FALSE END')
                . ' FROM (SELECT u.y = ANY (v.a) AS r FROM unnest(v.b) AS u(y)) AS s) END FROM (SELECT ' . "$array AS a, $other AS b) AS v)",
            default => null,
        };
    }

    /**
     * (SELECT … FROM <this>): the values once, as v; an array of more dimensions fails — a matrix read as an
     * array would count all its cells.
     *
     * @param array<string, string> $values name => SQL
     * @param list<string> $arrays the names that are arrays
     */
    private static function once(array $values, string $element, array $arrays): string
    {
        $inner = implode(', ', array_map(static fn (string $name, string $sql): string => "$sql AS $name", array_keys($values), $values));
        $outer = implode(', ', array_map(
            static fn (string $name): string => in_array($name, $arrays, true)
                ? "CASE WHEN array_ndims(w.$name) > 1 THEN ARRAY[CAST(CAST('not a one-dimensional array: ' || CAST(w.$name AS text) AS integer) AS $element)] ELSE w.$name END AS $name"
                : "w.$name AS $name",
            array_keys($values),
        ));

        return "(SELECT $outer FROM (SELECT $inner) AS w) AS v";
    }
}
