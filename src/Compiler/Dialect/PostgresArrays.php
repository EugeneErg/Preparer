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

    /**
     * unnest(a, b) WITH ORDINALITY: the standard's own, the shorter arrays running on with NULL. A matrix
     * fails, as in every operation.
     *
     * @param list<string> $arrays
     * @param list<ArrayOf> $of
     * @param list<string> $values
     */
    public static function unnest(array $arrays, array $of, string $alias, array $values, string $ordinality): string
    {
        $flat = array_map(static function (string $a, ArrayOf $o): string {
            $e = self::element($o->elementType());

            return "(SELECT v.a FROM " . self::once(['a' => "CAST($a AS {$e}[])"], $e, ['a']) . ')';
        }, $arrays, $of);

        return 'unnest(' . implode(', ', $flat) . ") WITH ORDINALITY AS $alias(" . implode(', ', $values) . ", $ordinality)";
    }

    /**
     * The failures are casts of their message to integer; the message ends by a volatile empty string, so
     * PostgreSQL does not cast it while planning, when it is made of constants — only when it is reached.
     *
     * @param list<string> $args
     */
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
                . " ELSE CAST(CAST('array element error: ' || v.i || ' of ' || cardinality(v.a) || CASE WHEN random() >= 0 THEN '' END AS integer) AS $e) END"
                . ' FROM ' . self::once(['a' => $array, 'i' => "CAST($b AS bigint)"], $e, ['a']) . ')',
            Func::ArrayCount => '(SELECT cardinality(v.a) FROM ' . self::once(['a' => $array], $e, ['a']) . ')',
            Func::ArrayTrim => '(SELECT CASE WHEN v.a IS NULL OR v.i IS NULL THEN NULL'
                . " WHEN v.i < 0 OR v.i > cardinality(v.a) THEN ARRAY[CAST(CAST('array element error: trim ' || v.i || ' of ' || cardinality(v.a) || CASE WHEN random() >= 0 THEN '' END AS integer) AS $e)]"
                . " WHEN v.i = cardinality(v.a) THEN CAST(ARRAY[] AS {$e}[])"
                . ' ELSE v.a[array_lower(v.a, 1) : array_lower(v.a, 1) + cardinality(v.a) - v.i - 1] END'
                . ' FROM ' . self::once(['a' => $array, 'i' => "CAST($b AS bigint)"], $e, ['a']) . ')',
            // the elements before, x, the elements after — or the array, NULLs up to i, x (the standard's SET a[i])
            Func::ArrayWith => '(SELECT CASE WHEN v.a IS NULL OR v.i IS NULL OR v.i < 1'
                . " THEN ARRAY[CAST(CAST('null value in array target or array element error: ' || COALESCE(CAST(v.i AS text), 'NULL') || CASE WHEN random() >= 0 THEN '' END AS integer) AS $e)]"
                . " WHEN v.i <= cardinality(v.a) THEN v.a[v.l : v.l + v.i - 2] || ARRAY[v.x] || v.a[v.l + v.i : v.l + cardinality(v.a) - 1]"
                . " ELSE v.a || array_fill(CAST(NULL AS $e), ARRAY[CAST(v.i - cardinality(v.a) - 1 AS integer)]) || ARRAY[v.x] END"
                . ' FROM ' . self::once(['a' => $array, 'i' => "CAST($b AS bigint)", 'x' => 'CAST(' . ($args[2] ?? 'NULL') . " AS $e)", 'l' => "COALESCE(array_lower($array, 1), 1)"], $e, ['a']) . ')',
            // NULL || an array is the array in PostgreSQL; NULL, as any operation on NULL, in the standard
            Func::ArrayConcat => '(SELECT CASE WHEN v.a IS NULL OR v.b IS NULL THEN NULL ELSE v.a || v.b END FROM '
                . self::once(['a' => $array, 'b' => $other], $e, ['a', 'b']) . ')',
            Func::ArrayCast => 'CAST(' . $array . ' AS ' . $e . '[])',
            Func::ArrayEquals => '(SELECT CASE WHEN v.a IS NULL OR v.b IS NULL THEN NULL WHEN cardinality(v.a) <> cardinality(v.b) THEN FALSE'
                . ' ELSE (SELECT CASE WHEN bool_or(u.x <> u.y) THEN FALSE WHEN bool_or(u.x IS NULL OR u.y IS NULL) THEN NULL ELSE TRUE END'
                . ' FROM unnest(v.a, v.b) AS u(x, y)) END FROM ' . self::once(['a' => $array, 'b' => $other], $e, ['a', 'b']) . ')',
            Func::ArrayLess, Func::ArrayLessOrEquals, Func::ArrayGreater, Func::ArrayGreaterOrEquals => self::ordered($fn, $array, $other, $e),
            Func::ArrayHas => "(CAST($b AS $e) = ANY ($array))",
            Func::ArrayContains, Func::ArrayOverlaps => '(SELECT CASE WHEN v.a IS NULL OR v.b IS NULL THEN NULL ELSE (SELECT '
                . ($fn === Func::ArrayContains
                    ? 'CASE WHEN bool_or(s.r IS FALSE) THEN FALSE WHEN bool_or(s.r IS NULL) THEN NULL ELSE TRUE END'
                    : 'CASE WHEN bool_or(s.r) THEN TRUE WHEN bool_or(s.r IS NULL) THEN NULL ELSE FALSE END')
                . ' FROM (SELECT u.y = ANY (v.a) AS r FROM unnest(v.b) AS u(y)) AS s) END FROM (SELECT ' . "$array AS a, $other AS b) AS v)",
            default => null,
        };
    }

    /** a < b and the like: k — the first place where the elements are not equal (unknown counts too). */
    private static function ordered(Func $fn, string $a, string $b, string $e): string
    {
        [$op, $strict] = self::operators($fn);
        $at = static fn (string $array): string => 'v.' . $array . '[v.l' . $array . ' + v.k - 1]';

        return '(SELECT CASE WHEN v.a IS NULL OR v.b IS NULL THEN NULL'
            . " WHEN v.k IS NULL THEN cardinality(v.a) $op cardinality(v.b)"
            . ' WHEN ' . $at('a') . ' IS NULL OR ' . $at('b') . ' IS NULL THEN NULL'
            . ' ELSE ' . $at('a') . " $strict " . $at('b') . ' END'
            . ' FROM (SELECT o.a, o.b, COALESCE(array_lower(o.a, 1), 1) AS la, COALESCE(array_lower(o.b, 1), 1) AS lb,'
            . ' (SELECT MIN(u.n) FROM unnest(o.a, o.b) WITH ORDINALITY AS u(x, y, n)'
            . ' WHERE u.n <= LEAST(cardinality(o.a), cardinality(o.b)) AND (u.x = u.y) IS NOT TRUE) AS k'
            . ' FROM ' . self::once(['a' => $a, 'b' => $b], $e, ['a', 'b'], 'o') . ') AS v)';
    }

    /** @return array{string, string} the operator, and the strict one for the elements that differ */
    public static function operators(Func $fn): array
    {
        return match ($fn) {
            Func::ArrayLess => ['<', '<'],
            Func::ArrayLessOrEquals => ['<=', '<'],
            Func::ArrayGreater => ['>', '>'],
            default => ['>=', '>'],
        };
    }

    /**
     * (SELECT … FROM <this>): the values once, as v; an array of more dimensions fails — a matrix read as an
     * array would count all its cells.
     *
     * @param array<string, string> $values name => SQL
     * @param list<string> $arrays the names that are arrays
     */
    private static function once(array $values, string $element, array $arrays, string $alias = 'v'): string
    {
        $inner = implode(', ', array_map(static fn (string $name, string $sql): string => "$sql AS $name", array_keys($values), $values));
        $outer = implode(', ', array_map(
            static fn (string $name): string => in_array($name, $arrays, true)
                ? "CASE WHEN array_ndims(w.$name) > 1 THEN ARRAY[CAST(CAST('not a one-dimensional array: ' || CAST(w.$name AS text) || CASE WHEN random() >= 0 THEN '' END AS integer) AS $element)] ELSE w.$name END AS $name"
                : "w.$name AS $name",
            array_keys($values),
        ));

        return "(SELECT $outer FROM (SELECT $inner) AS w) AS $alias";
    }
}
