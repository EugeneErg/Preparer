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
            TypeKind::Integer => 'int8range',
            TypeKind::Decimal => 'numrange',
            TypeKind::Date => 'daterange',
            default => $of->element->timeZone ? 'tstzrange' : 'tsrange',
        };
    }

    /** The type of a column: int4range for integers of up to 4 bytes (PostgreSQL has no int2range). */
    public static function columnType(ColumnType $element): string
    {
        return $element->kind === TypeKind::Integer && $element->bytes !== 8 ? 'int4range' : self::type(new RangeOf($element));
    }

    public static function element(RangeOf $of): string
    {
        return match ($of->element->kind) {
            TypeKind::Integer => 'bigint',
            // a decimal of its scale, as MySQL keeps it: [1.50, 2.25), not [1.5, 2.25)
            TypeKind::Decimal => $of->element->precision === 65 && $of->element->scale === 30 ? 'numeric' : sprintf('numeric(%d, %d)', $of->element->precision, $of->element->scale),
            TypeKind::Date => 'date',
            default => $of->element->timeZone ? 'timestamptz' : 'timestamp(6)',
        };
    }

    /** A range of one type as another of the same ends: int4range as int8range and back; empty stays empty. */
    public static function retyped(string $range, string $type, string $element): string
    {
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
            Func::RangeMake => "$type(CAST($a AS $element), CAST($b AS $element), '$bounds')",
            Func::RangeEmpty => "CAST('empty' AS $type)",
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
