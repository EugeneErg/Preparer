<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Value;

use EugeneErg\Preparer\Expression\CasesOf;
use DateTimeImmutable;
use EugeneErg\Preparer\Enum\SqlType;

/**
 * Values from the driver to PHP by the column's type, the same for every database
 * (drivers give strings, ints, floats or booleans as they like):
 * integer → int, numeric → string (no float rounding: it is usually money), float → float, boolean → bool,
 * date-time → DateTimeImmutable, interval → DateInterval, string → string, unknown → as the driver gave it.
 * NULL stays null.
 *
 * @internal
 */
final class Types
{
    /**
     * @param array<string, mixed> $row
     * @param array<string, SqlType|\EugeneErg\Preparer\Expression\ArrayOf|\EugeneErg\Preparer\Expression\RangeOf|\EugeneErg\Preparer\Schema\ColumnType|\EugeneErg\Preparer\Value\RowsText> $columns
     * @return array<string, mixed>
     */
    public static function row(array $row, array $columns): array
    {
        foreach ($row as $name => $value) {
            $type = $columns[$name] ?? SqlType::Unknown;
            $row[$name] = match (true) {
                $type instanceof RowsText => $type->read(is_string($value) ? $value : null),
                $value === null => null,
                $type instanceof \EugeneErg\Preparer\Schema\ColumnType && $type->cases !== null && is_scalar($value) => CasesOf::read($type, $value, $name),
                default => self::value($value, $type),
            };
        }

        return $row;
    }

    private static function value(mixed $value, SqlType|\EugeneErg\Preparer\Expression\ArrayOf|\EugeneErg\Preparer\Expression\RangeOf|\EugeneErg\Preparer\Schema\ColumnType $type): mixed
    {
        // PDO gives the bytes of PostgreSQL as a stream
        if (is_resource($value)) {
            $value = stream_get_contents($value);
        }

        if (!is_scalar($value)) {
            return $value;
        }

        // a set: the values of its bits (docs/set.md)
        if ($type instanceof \EugeneErg\Preparer\Schema\ColumnType && $type->kind === \EugeneErg\Preparer\Schema\TypeKind::Set) {
            return (new \EugeneErg\Preparer\Expression\SetOf($type->values))->names((string) $value);
        }

        // an element of an array or a range of numeric(): its digits, no zeros after the point
        if ($type instanceof \EugeneErg\Preparer\Schema\ColumnType) {
            return self::trimmed(is_float($value) ? self::decimal($value) : (string) $value);
        }

        if ($type instanceof \EugeneErg\Preparer\Expression\ArrayOf) {
            return ArrayText::decode((string) $value, $type);
        }

        if ($type instanceof \EugeneErg\Preparer\Expression\RangeOf) {
            return $type->multi ? RangeText::decodeMulti((string) $value, $type) : RangeText::decode((string) $value, $type);
        }

        return match ($type) {
            SqlType::Integer => (int) $value,
            SqlType::Numeric => is_float($value) ? self::decimal($value) : (string) $value,
            SqlType::Float => (float) $value,
            SqlType::String, SqlType::Json => (string) $value,
            SqlType::Inet => \EugeneErg\Preparer\Inet::of((string) $value),
            SqlType::TextVector => \EugeneErg\Preparer\TextVector::of((string) $value),
            SqlType::Path => \EugeneErg\Preparer\Path::fromDatabase((string) $value),
            SqlType::Box => \EugeneErg\Preparer\Box::fromDatabase((string) $value),
            SqlType::Circle => \EugeneErg\Preparer\Circle::fromDatabase((string) $value),
            SqlType::Line => \EugeneErg\Preparer\Line::fromDatabase((string) $value),
            SqlType::Segment => \EugeneErg\Preparer\Segment::fromDatabase((string) $value),
            SqlType::SolidPolygon => \EugeneErg\Preparer\SolidPolygon::fromDatabase((string) $value),
            SqlType::Point => \EugeneErg\Preparer\Point::fromDatabase((string) $value),
            SqlType::Geometry => \EugeneErg\Preparer\Geometry::fromDatabase((string) $value),
            SqlType::Set => $value, // its values come by its list (a ColumnType of the result)
            SqlType::Boolean => is_string($value) ? in_array(strtolower($value), ['1', 't', 'true', 'y', 'yes', 'on'], true) : (bool) $value,
            // 10:30:00.500000 of MySQL is 10:30:00.5 of PostgreSQL
            SqlType::Time => str_contains((string) $value, '.') ? rtrim(rtrim((string) $value, '0'), '.') : (string) $value,
            SqlType::DateTime => new DateTimeImmutable((string) $value),
            SqlType::Months => Intervals::months((int) $value),
            SqlType::Duration => Intervals::duration((int) $value),
            SqlType::Interval => Intervals::mixed(self::whole((string) $value)),
            SqlType::Unknown, SqlType::Array, SqlType::Range, SqlType::MultiRange => $value,
        };
    }

    /** A float some driver returned for a decimal: written without exponent and trailing zeros. */
    private static function decimal(float $value): string
    {
        $text = rtrim(rtrim(sprintf('%.15F', $value), '0'), '.');

        return $text === '-0' ? '0' : $text;
    }

    /**
     * A decimal of no set digits (ColumnType::numeric()) as every database gives it: 18.500 is 18.5, 18.000 is
     * 18 — MySQL keeps 30 digits after the point, PostgreSQL as many as were written or counted.
     *
     * @internal
     */
    public static function trimmed(string $value): string
    {
        if (!str_contains($value, '.') || preg_match('/[eE]/', $value) === 1) {
            return $value;
        }

        $text = rtrim(rtrim($value, '0'), '.');

        return $text === '-0' ? '0' : $text;
    }

    /** A whole number some driver wrote with a fraction (DECIMAL with a scale): its digits. */
    private static function whole(string $value): string
    {
        return explode('.', $value)[0];
    }
}
