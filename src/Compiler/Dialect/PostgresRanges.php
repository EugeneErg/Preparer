<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Expression\RangeOf;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;

/**
 * Ranges in PostgreSQL (docs/ranges.md): its own range types. In queries one for each kind of ends —
 * int8range, numrange, daterange, tsrange, tstzrange — so that any two meet; an int4range column is read as
 * int8range and written back.
 *
 * @internal
 */
final class PostgresRanges
{
    public static function type(RangeOf $of): string
    {
        return match ($of->element->kind) {
            TypeKind::Integer => 'int8',
            TypeKind::Decimal => 'num',
            TypeKind::Date => 'date',
            default => $of->element->timeZone ? 'tstz' : 'ts',
        } . ($of->multi ? 'multirange' : 'range');
    }

    /** The type of a column: int4range for integers of up to 4 bytes (PostgreSQL has no int2range). */
    public static function columnType(ColumnType $element, bool $multi = false): string
    {
        return $element->kind === TypeKind::Integer && $element->bytes !== 8 ? ($multi ? 'int4multirange' : 'int4range') : self::type(new RangeOf($element, $multi));
    }

    /** A multirange of one type as another of the same ends: int4multirange as int8multirange and back. */
    public static function retypedMulti(string $multirange, string $type, string $range, string $element, string $from): string
    {
        return "(SELECT CASE WHEN mv.m IS NOT NULL THEN $type(VARIADIC ARRAY(SELECT " . self::retyped('u.r', $range, $element)
            . " FROM unnest(mv.m) WITH ORDINALITY AS u(r, n) ORDER BY u.n)) END FROM (SELECT CAST($multirange AS $from) AS m) AS mv)";
    }

    public static function element(RangeOf $of): string
    {
        return match ($of->element->kind) {
            TypeKind::Integer => 'bigint',
            // a decimal of its scale, as MySQL keeps it: [1.50, 2.25), not [1.5, 2.25)
            TypeKind::Decimal => $of->element->unscaled() ? 'numeric' : sprintf('numeric(%d, %d)', $of->element->precision, $of->element->scale),
            TypeKind::Date => 'date',
            default => $of->element->timeZone ? 'timestamptz' : 'timestamp(6)',
        };
    }

    /** A range of one type as another of the same ends: int4range as int8range and back; empty stays empty. */
    public static function retyped(string $range, string $type, string $element, ?string $from = null): string
    {
        // a NULL of no type (a parameter) is typed first: isempty() takes ranges
        $range = $from === null ? $range : "CAST($range AS $from)";

        return "(SELECT CASE WHEN rv.r IS NULL THEN NULL WHEN isempty(rv.r) THEN CAST('empty' AS $type)"
            . " ELSE $type(CAST(lower(rv.r) AS $element), CAST(upper(rv.r) AS $element), CASE WHEN lower_inc(rv.r) THEN '[' ELSE '(' END || CASE WHEN upper_inc(rv.r) THEN ']' ELSE ')' END) END"
            . " FROM (SELECT $range AS r) AS rv)";
    }

    /**
     * @param list<string> $args
     */
    public static function call(Func $fn, string $option, array $args): string
    {
        [$range, $bounds] = array_pad(explode('|', $option), 2, '[)');
        $of = RangeOf::parse($range);
        [$a, $b] = array_pad($args, 2, 'NULL');
        $type = self::type($of);
        $element = self::element($of);

        return match ($fn) {
            Func::MultiMake => "$type(" . implode(', ', $args) . ')',
            Func::RangeMerge => "range_merge($a)",
            Func::RangeEmpty => $of->multi ? "$type()" : "CAST('empty' AS $type)",
            Func::RangeMake => "$type(CAST($a AS $element), CAST($b AS $element), '$bounds')",
            Func::RangeContains => "($a @> $b)",
            Func::RangeHas => "($a @> CAST($b AS $element))",
            Func::RangeOverlaps => "($a && $b)",
            Func::RangeLower => "lower($a)",
            Func::RangeUpper => "upper($a)",
            Func::RangeLowerIn => "lower_inc($a)",
            Func::RangeUpperIn => "upper_inc($a)",
            Func::RangeLowerEndless => "lower_inf($a)",
            Func::RangeUpperEndless => "upper_inf($a)",
            Func::RangeIsEmpty => "isempty($a)",
            Func::RangeBefore => "($a << $b)",
            Func::RangeAdjacent => "($a -|- $b)",
            Func::RangeEndsNotAfter => "($a &< $b)",
            Func::RangeStartsNotBefore => "($a &> $b)",
            Func::RangeUnion => "($a + $b)",
            Func::RangeIntersect => "($a * $b)",
            Func::RangeMinus => "($a - $b)",
            default => throw new \LogicException('Not a range function: ' . $fn->value),
        };
    }
}
