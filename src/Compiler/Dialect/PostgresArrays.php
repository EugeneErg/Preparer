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
    /*
     * The elements of jsonb are gone through as unnest(ARRAY(SELECT jsonb_array_elements(…))): the same
     * rows, but PostgreSQL takes an unnest() of an array for 10 rows and any other set function for 100 or
     * 1000 — in arrays of arrays, levels deep, its cost then passes jit_above_cost, and compiling the query
     * takes ~250 ms of a query of a millisecond. Two arrays side by side: one gone through, the other's
     * element taken by its number (y -> n), not a join of two such sets.
     */

    /** The element type arrays are taken as in queries: one for each SqlType, so that any two meet. */
    public static function element(SqlType $type, ?\EugeneErg\Preparer\Schema\ColumnType $column = null): string
    {
        return match ($type) {
            SqlType::DateTime => $column !== null && $column->timeZone ? 'timestamptz' : 'timestamp(6)',
            SqlType::Integer => 'bigint',
            SqlType::Numeric => 'numeric',
            SqlType::Float => 'double precision',
            SqlType::String => 'text',
            SqlType::Boolean => 'boolean',
            // an interval is its number (docs/arrays.md): months, microseconds, a mixed one's code
            SqlType::Months => 'integer',
            SqlType::Duration => 'bigint',
            SqlType::Interval => 'numeric',
            SqlType::Json => 'jsonb',
            // a date's array too: it reads as its midnight; a moment's array is timestamptz
            default => throw new \LogicException('An array of ' . $type->value . '.'),
        };
    }

    /** An array of arrays is jsonb in queries: T[] can only be a matrix, all rows of one length. */
    public static function type(ArrayOf $of): string
    {
        return match (true) {
            $of->matrix => self::element($of->inner()->elementType(), $of->inner()->element) . '[]',
            $of->nested() => 'jsonb',
            default => self::element($of->elementType(), $of->element) . '[]',
        };
    }

    /**
     * A matrix's value as it is, or a failure: a matrix is T[] of two dimensions; '{}' — no rows.
     * Another value in a column declared one (an array of one or three dimensions) is no matrix.
     */
    private static function checked(string $matrix): string
    {
        // kept of its own type: a cast would copy all of it; the failure, a slice of it, is of that type too
        return "(SELECT CASE WHEN array_ndims(c.m) <> 2 THEN c.m[1 : " . self::failure("'not a matrix: ' || CAST(c.m AS text)") . '] ELSE c.m END FROM (SELECT ' . $matrix . ' AS m) AS c)';
    }

    /** An integer that fails with $message when it is reached (not while planning). */
    public static function failure(string $message): string
    {
        return "CAST($message || CASE WHEN random() >= 0 THEN '' END AS integer)";
    }

    /** Row k of a checked matrix m, by PostgreSQL's own numbering: a one-dimensional T[], the element of queries. */
    private static function row(string $matrix, string $k, string $element): string
    {
        return "CAST(ARRAY(SELECT unnest($matrix" . "[$k : $k])) AS {$element}[])";
    }

    /** A matrix as the standard's array of arrays, jsonb: its rows in their order. */
    public static function matrixToJson(string $matrix, ArrayOf $of): string
    {
        $inner = $of->inner();
        $e = self::element($inner->elementType(), $inner->element);

        return "(SELECT CASE WHEN x.m IS NULL THEN CAST('null' AS jsonb) ELSE COALESCE((SELECT jsonb_agg(" . self::toJson(self::row('x.m', 'g.k', $e), $inner)
            . ' ORDER BY g.k) FROM unnest(ARRAY(SELECT generate_subscripts(x.m, 1))) AS g(k)), CAST(\'[]\' AS jsonb)) END FROM (SELECT ' . self::checked($matrix) . ' AS m) AS x)';
    }

    /**
     * The standard's array of arrays, jsonb, as a matrix: its rows of one length, none NULL or empty —
     * anything else fails, a matrix cannot keep it; [] — '{}', no rows.
     */
    public static function jsonToMatrix(string $json, ArrayOf $of): string
    {
        $inner = $of->inner();
        $e = self::element($inner->elementType(), $inner->element);
        $bad = "CASE WHEN jsonb_typeof(r.v) <> 'array' THEN TRUE WHEN jsonb_array_length(r.v) = 0 THEN TRUE"
            . " WHEN jsonb_typeof(z.j -> 0) <> 'array' THEN TRUE ELSE jsonb_array_length(r.v) <> jsonb_array_length(z.j -> 0) END";

        return "(SELECT CASE WHEN z.j IS NULL OR jsonb_typeof(z.j) = 'null' THEN NULL WHEN jsonb_array_length(z.j) = 0 THEN CAST(ARRAY[] AS {$e}[])"
            . " WHEN EXISTS (SELECT 1 FROM unnest(ARRAY(SELECT jsonb_array_elements(z.j))) AS r(v) WHERE $bad)"
            . " THEN ARRAY[ARRAY[CAST(CAST(CAST('not a matrix — rows of one length, none NULL or empty: ' || CAST(z.j AS text) || CASE WHEN random() >= 0 THEN '' END AS integer) AS text) AS $e)]]"
            . ' ELSE ARRAY(SELECT ' . self::fromJson('r.v', $inner) . " FROM unnest(ARRAY(SELECT jsonb_array_elements(z.j))) WITH ORDINALITY AS r(v, n) ORDER BY r.n) END FROM (SELECT $json AS j) AS z)";
    }

    /** An array as jsonb: an array of arrays is one already; a NULL is JSON's null. */
    public static function toJson(string $array, ArrayOf $of): string
    {
        if ($of->matrix) {
            return self::matrixToJson($array, $of);
        }

        if ($of->nested()) {
            return "COALESCE($array, 'null'::jsonb)";
        }

        // a decimal of a known scale keeps it in JSON: 1.50, as the column holds it
        $e = $of->element;

        // a time as JSON writes it in both databases (docs/arrays.md): 2026-01-02T03:04:05.000000, all six
        // digits; a moment in UTC, whatever the session's zone: one moment, one JSON string, equal as jsonb
        if ($e->kind === \EugeneErg\Preparer\Schema\TypeKind::DateTime) {
            [$cast, $text] = $e->timeZone
                ? ['timestamptz[]', "to_char(u.e AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"+00:00\"')"]
                : ['timestamp(6)[]', "to_char(u.e, 'YYYY-MM-DD\"T\"HH24:MI:SS.US')"];

            return "CASE WHEN CAST($array AS $cast) IS NULL THEN 'null'::jsonb ELSE COALESCE((SELECT jsonb_agg(to_jsonb($text) ORDER BY u.n)"
                . " FROM unnest(CAST($array AS $cast)) WITH ORDINALITY AS u(e, n)), '[]'::jsonb) END";
        }
        $type = match (true) {
            $e->kind === \EugeneErg\Preparer\Schema\TypeKind::Decimal && $e->precision <= 1000 && !$e->unscaled()
                => sprintf('numeric(%d, %d)[]', $e->precision, $e->scale),
            // a date as a date ("2026-01-02"), a uuid in small letters: as the column's check wants them
            $e->kind === \EugeneErg\Preparer\Schema\TypeKind::Date => 'date[]',
            $e->kind === \EugeneErg\Preparer\Schema\TypeKind::Uuid => 'uuid[]',
            default => self::type($of),
        };

        return "COALESCE(to_jsonb(CAST($array AS $type)), 'null'::jsonb)";
    }

    /** jsonb holding an array, as an array of $of in queries: T[] of its elements, in their order; JSON's null — NULL. */
    public static function fromJson(string $json, ArrayOf $of): string
    {
        if ($of->matrix) {
            return self::jsonToMatrix($json, $of);
        }

        if ($of->nested()) {
            return "NULLIF($json, 'null'::jsonb)";
        }

        $e = self::element($of->elementType(), $of->element);

        return "(SELECT CASE WHEN jsonb_typeof(z.j) = 'array' THEN ARRAY(SELECT CAST(t.v AS $e) FROM unnest(ARRAY(SELECT jsonb_array_elements_text(z.j))) WITH ORDINALITY AS t(v, n) ORDER BY t.n) END"
            . " FROM (SELECT $json AS j) AS z)";
    }

    /**
     * The CHECK of a jsonb column holding an array of arrays: arrays down to the leaves, the leaves of their
     * type and limits, each array's most elements — and the type as the standard writes it, by which the
     * column is read back as it was made.
     */
    public static function jsonCheck(string $column, \EugeneErg\Preparer\Schema\ColumnType $type): string
    {
        $checks = ["jsonb_typeof($column) = 'array'"];
        $path = '$';

        for ($level = $type; $level->kind === \EugeneErg\Preparer\Schema\TypeKind::Array; $level = $level->element) {
            if ($level->length !== null) {
                $checks[] = "NOT jsonb_path_exists($column, 'strict $path ? (@.size() > {$level->length})')";
            }

            // only arrays are gone into: a NULL element is a NULL, not an empty array
            $path .= $path === '$' ? '[*]' : ' ? (@.type() == "array")[*]';
            $element = $level->element ?? throw new \LogicException('An array without elements.');
            $bad = match ($element->kind) {
                \EugeneErg\Preparer\Schema\TypeKind::Array => '@.type() != "array"',
                \EugeneErg\Preparer\Schema\TypeKind::Integer => sprintf('@.type() != "number" || @ != @.floor() || @ < %s || @ > %s', ...$element->range()),
                \EugeneErg\Preparer\Schema\TypeKind::Decimal, \EugeneErg\Preparer\Schema\TypeKind::Float => '@.type() != "number"',
                \EugeneErg\Preparer\Schema\TypeKind::Boolean => '@.type() != "boolean"',
                \EugeneErg\Preparer\Schema\TypeKind::Date => '@.type() != "string" || !(@ like_regex "^\\\\d{4}-\\\\d{2}-\\\\d{2}$")',
                \EugeneErg\Preparer\Schema\TypeKind::DateTime => '@.type() != "string" || !(@ like_regex "^\\\\d{4}-\\\\d{2}-\\\\d{2}[ T]\\\\d{2}:\\\\d{2}:\\\\d{2}(\\\\.\\\\d+)?' . ($element->timeZone ? '[+-]\\\\d{2}:\\\\d{2}' : '') . '$")',
                \EugeneErg\Preparer\Schema\TypeKind::Months, \EugeneErg\Preparer\Schema\TypeKind::Duration, \EugeneErg\Preparer\Schema\TypeKind::Interval => '@.type() != "number"',
                \EugeneErg\Preparer\Schema\TypeKind::Time => '@.type() != "string" || !(@ like_regex "^\\\\d{2}:\\\\d{2}:\\\\d{2}(\\\\.\\\\d{6}){0,1}$")',
                \EugeneErg\Preparer\Schema\TypeKind::Uuid => '@.type() != "string" || !(@ like_regex "^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$")',
                default => '@.type() != "string"' . ($element->length === null ? '' : ' || @ like_regex "^.{' . ($element->length + 1) . '}" flag "s"'),
            };
            $checks[] = "NOT jsonb_path_exists($column, 'strict $path ? (@.type() != \"null\" && ($bad))')";
        }

        $checks[] = "'" . ArraySpelling::of($type) . "' IS NOT NULL";

        return implode(' AND ', $checks);
    }

    /** @param list<string> $elements */
    public static function value(array $elements, ArrayOf $of): string
    {
        // rows checked when built (ArrayValue): ARRAY[ARRAY[…], …] is the matrix itself
        if ($of->matrix) {
            return $elements === [] ? 'CAST(ARRAY[] AS ' . self::type($of) . ')' : 'ARRAY[' . implode(', ', $elements) . ']';
        }

        if ($of->nested()) {
            return $elements === []
                ? "CAST('[]' AS jsonb)"
                : 'jsonb_build_array(' . implode(', ', array_map(static fn (string $e): string => self::toJson($e, $of->inner()), $elements)) . ')';
        }

        $element = self::element($of->elementType(), $of->element);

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
        if (array_filter($of, static fn (ArrayOf $o): bool => $o->nested()) !== []) {
            // an array of arrays among them: their numbers 1…longest, each element taken by its number
            // a matrix: checked once, its rows by its own numbering
            $arrays = array_map(
                static fn (string $a, ArrayOf $o): string => $o->matrix ? self::checked($a) : $a,
                $arrays,
                $of,
            );
            $lengths = array_map(
                static fn (string $a, ArrayOf $o): string => match (true) {
                    $o->matrix => "COALESCE(array_length($a, 1), 0)",
                    $o->nested() => "COALESCE(jsonb_array_length($a), 0)",
                    default => 'COALESCE(cardinality(' . "CAST($a AS " . self::type($o) . ')), 0)',
                },
                $arrays,
                $of,
            );
            $columns = array_map(
                static fn (string $a, ArrayOf $o, string $name): string => ($o->matrix
                    ? "CASE WHEN k.n <= array_length($a, 1) THEN " . self::row($a, "array_lower($a, 1) + k.n - 1", self::element($o->inner()->elementType(), $o->inner()->element)) . ' END'
                    : ($o->nested()
                    ? self::fromJson("$a -> CAST(k.n - 1 AS integer)", $o->inner())
                    : "(CAST($a AS " . self::type($o) . "))[COALESCE(array_lower(CAST($a AS " . self::type($o) . '), 1), 1) + k.n - 1]')) . " AS $name",
                $arrays,
                $of,
                $values,
            );

            return 'LATERAL (SELECT ' . implode(', ', $columns) . ", k.n AS $ordinality FROM unnest(ARRAY(SELECT generate_series(1, GREATEST(" . implode(', ', $lengths) . ")))) AS k(n)) AS $alias";
        }

        $flat = array_map(static function (string $a, ArrayOf $o): string {
            $e = self::element($o->elementType(), $o->element);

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
    public static function call(Func $fn, ArrayOf $of, array $args): ?string
    {
        if ($of->matrix) {
            return self::matrix($fn, $of, $args);
        }

        if ($of->nested()) {
            return self::nested($fn, $of, $args);
        }

        $type = $of->elementType();
        $e = self::element($type, $of->element);
        $a = $args[0] ?? 'NULL';
        $b = $args[1] ?? 'NULL';
        $array = "CAST($a AS {$e}[])";
        $other = "CAST($b AS {$e}[])";

        return match ($fn) {
            Func::ArrayAt, Func::JsonArrayAt => '(SELECT CASE WHEN v.a IS NULL OR v.i IS NULL THEN NULL'
                . ($fn === Func::JsonArrayAt ? ' WHEN v.i > cardinality(v.a) THEN NULL' : '')
                . ' WHEN v.i BETWEEN 1 AND cardinality(v.a) THEN v.a[array_lower(v.a, 1) + v.i - 1]'
                . " ELSE CAST(CAST(CAST('array element error: ' || v.i || ' of ' || cardinality(v.a) || CASE WHEN random() >= 0 THEN '' END AS integer) AS text) AS $e) END"
                . ' FROM ' . self::once(['a' => $array, 'i' => "CAST($b AS bigint)"], $e, ['a']) . ')',
            Func::ArrayCount => '(SELECT cardinality(v.a) FROM ' . self::once(['a' => $array], $e, ['a']) . ')',
            Func::ArrayTrim => '(SELECT CASE WHEN v.a IS NULL OR v.i IS NULL THEN NULL'
                . " WHEN v.i < 0 OR v.i > cardinality(v.a) THEN ARRAY[CAST(CAST(CAST('array element error: trim ' || v.i || ' of ' || cardinality(v.a) || CASE WHEN random() >= 0 THEN '' END AS integer) AS text) AS $e)]"
                . " WHEN v.i = cardinality(v.a) THEN CAST(ARRAY[] AS {$e}[])"
                . ' ELSE v.a[array_lower(v.a, 1) : array_lower(v.a, 1) + cardinality(v.a) - v.i - 1] END'
                . ' FROM ' . self::once(['a' => $array, 'i' => "CAST($b AS bigint)"], $e, ['a']) . ')',
            // the elements before, x, the elements after — or the array, NULLs up to i, x (the standard's SET a[i])
            Func::ArrayWith => '(SELECT CASE WHEN v.a IS NULL OR v.i IS NULL OR v.i < 1'
                . " THEN ARRAY[CAST(CAST(CAST('null value in array target or array element error: ' || COALESCE(CAST(v.i AS text), 'NULL') || CASE WHEN random() >= 0 THEN '' END AS integer) AS text) AS $e)]"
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
            Func::ArrayLess, Func::ArrayLessOrEquals, Func::ArrayGreater, Func::ArrayGreaterOrEquals => self::ordered($fn, $array, $other, $e, $type === SqlType::Interval),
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
     * has(), contains(), overlaps() by the operators GIN has: they say FALSE where ours say NULL, and TRUE of the same.
     */
    public static function found(Func $fn, ArrayOf $of, string $array, string $other): string
    {
        $e = self::element($of->elementType(), $of->element);

        return "(CAST($array AS {$e}[]) " . ($fn === Func::ArrayOverlaps ? '&&' : '@>') . ' ' . ($fn === Func::ArrayHas ? "ARRAY[CAST($other AS $e)]" : "CAST($other AS {$e}[])") . ')';
    }

    /**
     * An array of arrays, jsonb: the same operations by its elements, each converted to and from the
     * inner array's form. =, as the standard says, element by element down to the leaves.
     *
     * @param list<string> $args
     */
    private static function nested(Func $fn, ArrayOf $of, array $args): string
    {
        $a = $args[0] ?? 'NULL';
        $b = $args[1] ?? 'NULL';
        $inner = $of->inner();
        $fail = static fn (string $message, string $as): string => "CAST(to_jsonb(CAST($message || CASE WHEN random() >= 0 THEN '' END AS integer)) AS $as)";
        $innerFail = static fn (string $message): string => $inner->nested()
            ? $fail($message, 'jsonb')
            : 'ARRAY[CAST(CAST(CAST(' . $message . " || CASE WHEN random() >= 0 THEN '' END AS integer) AS text) AS " . self::element($inner->elementType(), $inner->element) . ')]';

        return match ($fn) {
            Func::ArrayAt, Func::JsonArrayAt => '(SELECT CASE WHEN v.a IS NULL OR v.i IS NULL' . ($fn === Func::JsonArrayAt ? ' OR v.i > jsonb_array_length(v.a)' : '')
                . ' THEN NULL WHEN v.i BETWEEN 1 AND jsonb_array_length(v.a) THEN '
                . self::fromJson('v.a -> CAST(v.i - 1 AS integer)', $inner)
                . ' ELSE ' . $innerFail("'array element error: ' || v.i || ' of ' || jsonb_array_length(v.a)") . " END FROM (SELECT $a AS a, CAST($b AS bigint) AS i) AS v)",
            Func::ArrayCount => "jsonb_array_length($a)",
            Func::ArrayTrim => '(SELECT CASE WHEN v.a IS NULL OR v.i IS NULL THEN NULL WHEN v.i < 0 OR v.i > jsonb_array_length(v.a) THEN '
                . $fail("'array element error: trim ' || v.i || ' of ' || jsonb_array_length(v.a)", 'jsonb')
                . " ELSE COALESCE((SELECT jsonb_agg(t.v ORDER BY t.n) FROM unnest(ARRAY(SELECT jsonb_array_elements(v.a))) WITH ORDINALITY AS t(v, n) WHERE t.n <= jsonb_array_length(v.a) - v.i), CAST('[]' AS jsonb)) END"
                . " FROM (SELECT $a AS a, CAST($b AS bigint) AS i) AS v)",
            Func::ArrayConcat => "(SELECT CASE WHEN v.a IS NULL OR v.b IS NULL THEN NULL ELSE v.a || v.b END FROM (SELECT $a AS a, $b AS b) AS v)",
            Func::ArrayWith => '(SELECT CASE WHEN v.a IS NULL OR v.i IS NULL OR v.i < 1 THEN '
                . $fail("'null value in array target or array element error: ' || COALESCE(CAST(v.i AS text), 'NULL')", 'jsonb')
                . ' WHEN v.i <= jsonb_array_length(v.a) THEN jsonb_set(v.a, ARRAY[CAST(v.i - 1 AS text)], v.x)'
                . " ELSE v.a || COALESCE((SELECT jsonb_agg(CAST(NULL AS integer)) FROM generate_series(1, v.i - jsonb_array_length(v.a) - 1)), CAST('[]' AS jsonb)) || jsonb_build_array(v.x) END"
                . " FROM (SELECT $a AS a, CAST($b AS bigint) AS i, " . self::toJson($args[2] ?? 'NULL', $inner) . ' AS x) AS v)',
            Func::ArrayEquals => self::equalJson($a, $b, $of, 0),
            Func::ArrayHas => "(SELECT CASE WHEN jsonb_typeof(hv.a) IS DISTINCT FROM 'array' THEN NULL ELSE " . self::hasJson('hv.a', 'hv.y', $of, 0)
                . " END FROM (SELECT $a AS a, " . self::toJson($b, $inner) . ' AS y) AS hv)',
            Func::ArrayContains, Func::ArrayOverlaps => "(SELECT CASE WHEN jsonb_typeof(cv.a) IS DISTINCT FROM 'array' OR jsonb_typeof(cv.b) IS DISTINCT FROM 'array' THEN NULL ELSE (SELECT "
                . ($fn === Func::ArrayContains
                    ? 'CASE WHEN bool_or(c.r IS FALSE) THEN FALSE WHEN bool_or(c.r IS NULL) THEN NULL ELSE TRUE END'
                    : 'CASE WHEN bool_or(c.r) THEN TRUE WHEN bool_or(c.r IS NULL) THEN NULL ELSE FALSE END')
                . ' FROM (SELECT ' . self::hasJson('cv.a', 'q.v', $of, 0) . " AS r FROM unnest(ARRAY(SELECT jsonb_array_elements(cv.b))) AS q(v)) AS c) END FROM (SELECT $a AS a, $b AS b) AS cv)",
            Func::ArrayLess, Func::ArrayLessOrEquals, Func::ArrayGreater, Func::ArrayGreaterOrEquals => '(' . self::compareJson($a, $b, $of, 0) . ' ' . self::operators($fn)[0] . ' 0)',
            default => throw new \EugeneErg\Preparer\Exception\PlacementException(
                \EugeneErg\Preparer\Exception\PlacementError::FeatureNotSupported,
                'This operation on an array of arrays: not yet (docs/arrays.md).',
            ),
        };
    }

    /**
     * A matrix (docs/arrays.md): what keeps it a matrix goes on it as it is — a row, the count, trimming;
     * the rest takes it as the standard's array of arrays first (ArrayType::loose()).
     *
     * @param list<string> $args
     */
    private static function matrix(Func $fn, ArrayOf $of, array $args): string
    {
        $inner = $of->inner();
        $e = self::element($inner->elementType(), $inner->element);
        $fail = static fn (string $message): string => "CAST(CAST(" . self::failure($message) . " AS text) AS $e)";
        // v: the matrix checked, of its own type; the number, its first row's number, its rows
        $from = ' FROM (SELECT w.m AS a, w.i, COALESCE(array_lower(w.m, 1), 1) AS l, CASE WHEN w.m IS NOT NULL THEN COALESCE(array_length(w.m, 1), 0) END AS r'
            . ' FROM (SELECT ' . self::checked($args[0] ?? 'NULL') . ' AS m, CAST(' . ($args[1] ?? 'NULL') . ' AS bigint) AS i) AS w) AS v)';

        return match ($fn) {
            Func::ArrayAt => '(SELECT CASE WHEN v.a IS NULL OR v.i IS NULL THEN NULL WHEN v.i BETWEEN 1 AND v.r THEN ' . self::row('v.a', 'v.l + v.i - 1', $e)
                . ' ELSE ARRAY[' . $fail("'array element error: ' || v.i || ' of ' || v.r") . '] END' . $from,
            Func::ArrayCount => '(SELECT v.r' . $from,
            Func::ArrayTrim => '(SELECT CASE WHEN v.a IS NULL OR v.i IS NULL THEN NULL'
                . ' WHEN v.i < 0 OR v.i > v.r THEN v.a[1 : ' . self::failure("'array element error: trim ' || v.i || ' of ' || v.r") . ']'
                . ' WHEN v.i = v.r THEN v.a[1 : 0] ELSE v.a[v.l : v.l + v.r - v.i - 1] END' . $from,
            default => throw new \LogicException('A matrix goes to ' . $fn->value . ' as an array of arrays (ArrayType::loose()).'),
        };
    }

    /** Some element of jsonb array $a equals $y, as = says: TRUE; none, but one is unknown: NULL; else FALSE. */
    private static function hasJson(string $a, string $y, ArrayOf $of, int $level): string
    {
        return "(SELECT CASE WHEN bool_or(t$level.r) THEN TRUE WHEN bool_or(t$level.r IS NULL) THEN NULL ELSE FALSE END"
            . ' FROM (SELECT ' . self::equalJson("h$level.v", $y, $of->inner(), $level + 1) . " AS r FROM unnest(ARRAY(SELECT jsonb_array_elements($a))) AS h$level(v)) AS t$level)";
    }

    /**
     * How jsonb arrays x and y compare, as the standard orders rows: -1, 0, 1 at the first elements that are
     * not equal; NULL when one of those is NULL (or unknown, down in arrays of arrays); all equal up to the
     * shorter — by their counts.
     */
    private static function compareJson(string $x, string $y, ArrayOf $of, int $level): string
    {
        $m = "m$level";
        $e = "ce$level";
        $f = "cf$level";

        if ($of->nested()) {
            $element = self::compareJson("$e.v", "$f.v", $of->inner(), $level + 1);
        } else {
            $type = self::element($of->elementType(), $of->element);
            $p = "CAST($e.v #>> '{}' AS $type)";
            $q = "CAST($f.v #>> '{}' AS $type)";
            $element = $of->elementType() === SqlType::Interval
                ? "CASE WHEN $p IS NULL OR $q IS NULL THEN NULL WHEN $p = $q THEN 0 WHEN " . self::intervalLess('<', $p, $q) . ' THEN -1 WHEN ' . self::intervalLess('>', $p, $q) . ' THEN 1 END'
                : "CASE WHEN $p IS NULL OR $q IS NULL THEN NULL WHEN $p < $q THEN -1 WHEN $p > $q THEN 1 ELSE 0 END";
        }

        return "(SELECT CASE WHEN jsonb_typeof($m.x) IS DISTINCT FROM 'array' OR jsonb_typeof($m.y) IS DISTINCT FROM 'array' THEN NULL"
            . " ELSE (SELECT CASE WHEN count(*) = 0 THEN sign(jsonb_array_length($m.x) - jsonb_array_length($m.y)) ELSE (array_agg(d$level.c ORDER BY d$level.n))[1] END"
            . " FROM (SELECT $e.n, $element AS c FROM unnest(ARRAY(SELECT jsonb_array_elements($m.x))) WITH ORDINALITY AS $e(v, n)"
            . " CROSS JOIN LATERAL (SELECT $m.y -> CAST($e.n - 1 AS integer) AS v) AS $f WHERE $e.n <= jsonb_array_length($m.y)) AS d$level WHERE d$level.c IS DISTINCT FROM 0) END"
            . " FROM (SELECT $x AS x, $y AS y) AS $m)";
    }

    /**
     * What an array of arrays sorts by: an array of rows, each holding an inner array — PostgreSQL orders
     * those as ours: element by element, the shorter first, NULL after all.
     */
    public static function sortKey(string $json, ArrayOf $of, int $level = 0): string
    {
        $inner = $of->inner();
        $value = $inner->nested() ? self::sortKey("k$level.v", $inner, $level + 1) : self::fromJson("k$level.v", $inner);

        return "(SELECT CASE WHEN jsonb_typeof(z$level.j) = 'array' THEN ARRAY(SELECT ROW($value) FROM unnest(ARRAY(SELECT jsonb_array_elements(z$level.j))) WITH ORDINALITY AS k$level(v, n) ORDER BY k$level.n) END"
            . " FROM (SELECT $json AS j) AS z$level)";
    }

    /** time[] as text[]: 03:04:05, or 03:04:05.500000 with a fraction — the text MySQL keeps too. */
    public static function timeText(string $array, int $fraction): string
    {
        $text = $fraction === 0 ? 'CAST(u.e AS text)' : "to_char(CAST(u.e AS interval), 'HH24:MI:SS.US')";

        return "(SELECT CASE WHEN q.a IS NOT NULL THEN ARRAY(SELECT $text FROM unnest(q.a) WITH ORDINALITY AS u(e, n) ORDER BY u.n) END FROM (SELECT $array AS a) AS q)";
    }

    /**
     * Mixed intervals compared as docs/intervals.md says: TRUE after any date, FALSE after none, NULL when it
     * depends on the date (one month and 30 days).
     */
    private static function intervalLess(string $op, string $x, string $y): string
    {
        return IntervalOrder::compare($op, $x, $y, 'numeric', PostgresDates::monthDays(...));
    }

    /** An array as the JSON of toJson() (docs/arrays.md): jsonb as queries keep arrays of arrays; NULL — NULL. */
    public static function export(string $array, ArrayOf $of, int $level = 0): string
    {
        $leaf = $of->leaf()->sqlType();

        if (in_array($leaf, [SqlType::Months, SqlType::Duration, SqlType::Interval], true)) {
            // an interval as ISO 8601 text (IntervalText), the arrays around it kept
            $json = $of->matrix ? self::matrixToJson($array, $of) : ($of->nested() ? $array : self::toJson($array, $of));
            $of = $of->matrix ? $of->free() : $of;

            return "NULLIF(" . self::intervalsAsText($json, $of, $level) . ", 'null'::jsonb)";
        }

        return match (true) {
            $of->matrix => self::matrixToJson($array, $of),
            $of->nested() => $array,
            default => "NULLIF(" . self::toJson($array, $of) . ", 'null'::jsonb)",
        };
    }

    /** jsonb of intervals as numbers, down to the leaves, as their text. */
    private static function intervalsAsText(string $json, ArrayOf $of, int $level): string
    {
        $value = $of->nested()
            ? self::intervalsAsText("w$level.v", $of->inner(), $level + 1)
            : 'to_jsonb(' . IntervalText::write(
                "CAST(w$level.v #>> '{}' AS numeric)",
                $of->elementType(),
                static fn (string $n): string => "CAST($n AS text)",
                PostgresDates::intervalMonths(...),
                PostgresDates::intervalTime(...),
            ) . ')';

        return "(SELECT CASE WHEN jsonb_typeof(z$level.j) = 'array' THEN COALESCE((SELECT jsonb_agg(CASE WHEN jsonb_typeof(w$level.v) = 'null' THEN 'null'::jsonb ELSE $value END ORDER BY w$level.n)"
            . " FROM unnest(ARRAY(SELECT jsonb_array_elements(z$level.j))) WITH ORDINALITY AS w$level(v, n)), CAST('[]' AS jsonb)) ELSE 'null'::jsonb END FROM (SELECT $json AS j) AS z$level)";
    }

    /**
     * A JSON array as an array of $of, each element checked to be of its kind (docs/arrays.md): JSON null
     * in it — NULL; SQL NULL — NULL; anything else fails, as ::numeric of a string does.
     */
    public static function import(string $json, ArrayOf $of, int $level = 0): string
    {
        $i = "i$level";
        $u = "u$level";
        $kind = "jsonb_typeof($u.v)";
        $failure = static fn (string $what): string => self::failure("'cannot read a JSON array of $what: ' || CAST($u.v AS text)");

        if ($of->nested()) {
            $inner = $of->inner();
            $value = "CASE WHEN $kind = 'null' THEN 'null'::jsonb WHEN $kind <> 'array' THEN to_jsonb(" . $failure('arrays') . ') ELSE '
                . self::toJson(self::import("$u.v", $inner, $level + 1), $inner) . ' END';
            $array = "COALESCE((SELECT jsonb_agg($value ORDER BY $u.n) FROM unnest(ARRAY(SELECT jsonb_array_elements($i.j))) WITH ORDINALITY AS $u(v, n)), CAST('[]' AS jsonb))";
            $bad = 'to_jsonb(' . self::failure("'not a JSON array: ' || CAST($i.j AS text)") . ')';
        } else {
            $e = self::element($of->elementType(), $of->element);
            [$what, $checks, $value] = self::leafFromJson("$u.v", $of->element);
            $checks = implode(' ', array_map(static fn (string $check): string => "WHEN $check THEN CAST(CAST(" . $failure($what) . " AS text) AS $e)", $checks));
            $array = "ARRAY(SELECT CASE WHEN $kind = 'null' THEN NULL $checks ELSE CAST($value AS $e) END"
                . " FROM unnest(ARRAY(SELECT jsonb_array_elements($i.j))) WITH ORDINALITY AS $u(v, n) ORDER BY $u.n)";
            $bad = "ARRAY[CAST(CAST(" . self::failure("'not a JSON array: ' || CAST($i.j AS text)") . " AS text) AS $e)]";
        }

        return "(SELECT CASE WHEN $i.j IS NULL THEN NULL WHEN jsonb_typeof($i.j) <> 'array' THEN $bad ELSE $array END FROM (SELECT CAST($json AS jsonb) AS j) AS $i)";
    }

    /** A JSON value as one of $type (JsonMember). */
    public static function member(string $json, \EugeneErg\Preparer\Schema\ColumnType $type): string
    {
        if ($type->kind === \EugeneErg\Preparer\Schema\TypeKind::Json) {
            return "NULLIF($json, 'null'::jsonb)";
        }

        $e = $type->sqlType() === SqlType::Time ? 'time' : self::element($type->sqlType(), $type);
        [$what, $checks, $value] = self::leafFromJson('m.v', $type);
        $checks = implode(' ', array_map(static fn (string $check): string => "WHEN $check THEN CAST(CAST(" . self::failure("'cannot read JSON as $what: ' || CAST(m.v AS text)") . " AS text) AS $e)", $checks));

        return "(SELECT CASE WHEN jsonb_typeof(m.v) = 'null' THEN NULL $checks ELSE CAST($value AS $e) END FROM (SELECT $json AS v) AS m)";
    }

    /**
     * A JSON value as an element of $type: what it is called, the checks that fail it (in their order —
     * the value is read only past them), the value.
     *
     * @return array{string, list<string>, string}
     */
    private static function leafFromJson(string $v, \EugeneErg\Preparer\Schema\ColumnType $type): array
    {
        $kind = "jsonb_typeof($v)";
        $text = "($v #>> '{}')";
        $number = "CAST($text AS numeric)";
        $date = '\\d{4}-\\d{2}-\\d{2}';
        $time = $date . '[ T]\\d{2}:\\d{2}:\\d{2}(\\.\\d{1,6}){0,1}'; // no ? in SQL text: it would be read as a parameter

        return match ($type->kind) {
            \EugeneErg\Preparer\Schema\TypeKind::Integer => ['integers', ["$kind <> 'number'", "$number <> trunc($number)"], "CAST($number AS bigint)"],
            \EugeneErg\Preparer\Schema\TypeKind::Decimal => ['numbers', ["$kind <> 'number'"],
                $type->unscaled() ? $number : sprintf('CAST(%s AS numeric(%d, %d))', $number, $type->precision, $type->scale)],
            \EugeneErg\Preparer\Schema\TypeKind::Float => ['numbers', ["$kind <> 'number'"], "CAST($text AS double precision)"],
            \EugeneErg\Preparer\Schema\TypeKind::Boolean => ['booleans', ["$kind <> 'boolean'"], "CAST($text AS boolean)"],
            \EugeneErg\Preparer\Schema\TypeKind::Months, \EugeneErg\Preparer\Schema\TypeKind::Duration, \EugeneErg\Preparer\Schema\TypeKind::Interval => (static function () use ($kind, $text, $type): array {
                [$checks, $value] = IntervalText::read(
                    $text,
                    $type->sqlType(),
                    static fn (string $t, string $unit, bool $time): string => "substring(split_part($t, 'T', " . ($time ? 2 : 1) . ") from '([-]{0,1}[0-9]+([.][0-9]{1,6}){0,1})$unit')",
                    static fn (string $t): string => "($t ~ '" . IntervalText::PATTERN . "')",
                    'numeric',
                );

                return ['intervals', ["$kind <> 'string'", ...$checks], $value];
            })(),
            \EugeneErg\Preparer\Schema\TypeKind::Time => ['times of day', ["$kind <> 'string'", "$text !~ '^\\d{2}:\\d{2}:\\d{2}(\\.\\d{1,6}){0,1}\$'"],
                $type->fraction === 0 ? "CAST(CAST($text AS time(0)) AS text)" : sprintf("to_char(CAST(CAST(%s AS time(%d)) AS interval), 'HH24:MI:SS.US')", $text, $type->fraction)],
            \EugeneErg\Preparer\Schema\TypeKind::Uuid => ['uuids', ["$kind <> 'string'", "$text !~ '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$'"], "CAST(CAST($text AS uuid) AS text)"],
            \EugeneErg\Preparer\Schema\TypeKind::Date => ['dates', ["$kind <> 'string'", "$text !~ '^$date\$'"], "CAST($text AS date)"],
            // a time with a zone is a moment, one without a time of a clock: neither is taken for the other
            \EugeneErg\Preparer\Schema\TypeKind::DateTime => $type->timeZone
                ? ['moments', ["$kind <> 'string'", "$text !~ '^{$time}[+-]\\d{2}:\\d{2}\$'"], "CAST($text AS timestamptz)"]
                : ['times', ["$kind <> 'string'", "$text !~ '^{$time}\$'"], "CAST($text AS timestamp(6))"],
            \EugeneErg\Preparer\Schema\TypeKind::Json => ['JSON', [], $v],
            default => ['strings', ["$kind <> 'string'"], $text],
        };
    }

    /** CAST of an array of arrays: the leaves cast, the arrays kept — NULL ones too. */
    public static function castJson(string $json, ArrayOf $from, ArrayOf $to, int $level = 0): string
    {
        $value = $from->inner()->nested()
            ? self::castJson("x$level.v", $from->inner(), $to->inner(), $level + 1)
            : self::toJson('CAST(' . self::fromJson("x$level.v", $from->inner()) . ' AS ' . self::type($to->inner()) . ')', $to->inner());
        $array = "COALESCE((SELECT jsonb_agg($value ORDER BY x$level.n) FROM unnest(ARRAY(SELECT jsonb_array_elements(y$level.j))) WITH ORDINALITY AS x$level(v, n)), CAST('[]' AS jsonb))";

        return "(SELECT CASE WHEN jsonb_typeof(y$level.j) = 'array' THEN $array END FROM (SELECT $json AS j) AS y$level)";
    }

    /** x = y of jsonb arrays as the standard says: element by element, a NULL anywhere it decides — NULL. */
    private static function equalJson(string $x, string $y, ArrayOf $of, int $level): string
    {
        $p = "p$level";
        $elements = $of->nested()
            ? self::equalJson("e$level.v", "f$level.v", $of->inner(), $level + 1)
            : "CASE WHEN jsonb_typeof(e$level.v) = 'null' OR jsonb_typeof(f$level.v) = 'null' THEN NULL ELSE e$level.v = f$level.v END";

        return "(SELECT CASE WHEN $p.x IS NULL OR $p.y IS NULL OR jsonb_typeof($p.x) = 'null' OR jsonb_typeof($p.y) = 'null' THEN NULL"
            . " WHEN jsonb_array_length($p.x) <> jsonb_array_length($p.y) THEN FALSE"
            . " ELSE (SELECT CASE WHEN bool_or(s$level.r IS FALSE) THEN FALSE WHEN bool_or(s$level.r IS NULL) THEN NULL ELSE TRUE END"
            . " FROM (SELECT $elements AS r FROM unnest(ARRAY(SELECT jsonb_array_elements($p.x))) WITH ORDINALITY AS e$level(v, n)"
            . " CROSS JOIN LATERAL (SELECT $p.y -> CAST(e$level.n - 1 AS integer) AS v) AS f$level) AS s$level) END"
            . " FROM (SELECT $x AS x, $y AS y) AS $p)";
    }

    /** a < b and the like: k — the first place where the elements are not equal (unknown counts too). */
    private static function ordered(Func $fn, string $a, string $b, string $e, bool $mixed = false): string
    {
        [$op, $strict] = self::operators($fn);
        $less = static fn (string $x, string $y): string => $mixed ? self::intervalLess($strict, $x, $y) : "$x $strict $y";
        $at = static fn (string $array): string => 'v.' . $array . '[v.l' . $array . ' + v.k - 1]';

        return '(SELECT CASE WHEN v.a IS NULL OR v.b IS NULL THEN NULL'
            . " WHEN v.k IS NULL THEN cardinality(v.a) $op cardinality(v.b)"
            . ' WHEN ' . $at('a') . ' IS NULL OR ' . $at('b') . ' IS NULL THEN NULL'
            . ' ELSE ' . $less($at('a'), $at('b')) . ' END'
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
                ? "CASE WHEN array_ndims(w.$name) > 1 THEN ARRAY[CAST(CAST(CAST('not a one-dimensional array: ' || CAST(w.$name AS text) || CASE WHEN random() >= 0 THEN '' END AS integer) AS text) AS $element)] ELSE w.$name END AS $name"
                : "w.$name AS $name",
            array_keys($values),
        ));

        return "(SELECT $outer FROM (SELECT $inner) AS w) AS $alias";
    }
}
