<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;
use InvalidArgumentException;

/**
 * A number written as text. PHP has no decimal type, its float keeps some 15 digits, and databases give decimals as strings:
 * '12345678901234567.02' is a number of all its digits.
 *
 * @internal
 */
final class Number
{
    private const TYPES = [SqlType::Integer, SqlType::Numeric, SqlType::Float];

    /** @param SqlType $beside the type of the number it stands beside */
    public static function of(string $text, SqlType $beside = SqlType::Numeric): Literal
    {
        if (preg_match('/^[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?$/D', $text) !== 1) {
            throw new InvalidArgumentException(sprintf("'%s' stands where a number is wanted: a number is written '12.50'.", $text));
        }

        // a whole one that PHP keeps is a number of PHP
        return preg_match('/^[+-]?\d{1,18}$/D', $text) === 1
            ? new Literal((int) $text)
            : new Literal(ltrim($text, '+'), $beside === SqlType::Integer ? SqlType::Numeric : $beside);
    }

    /** PHP writes 14 digits of a float, "precision" of php.ini, and drivers send what it writes: a longer one goes as its text. */
    public static function ofFloat(float $value): float|string
    {
        return is_finite($value) && (float) sprintf('%.14G', $value) !== $value ? var_export($value, true) : $value;
    }

    /** 1.5 of a string of SQL: a number of PHP when that is the same number. */
    public static function written(string $digits): Literal
    {
        $digits = (string) preg_replace(['/^\./', '/\.(?=e|$)/Di'], ['0.', '.0'], $digits); // .5 and 5. of SQL
        if (preg_match('/^(\d+)(?:\.(\d+))?e([+-]?\d{1,3})$/Di', $digits, $m) === 1) {
            return self::shifted($m[1], $m[2], (int) $m[3]);
        }

        $float = (float) $digits;
        $same = str_contains($digits, '.') && json_encode($float) === (rtrim(rtrim($digits, '0'), '.') ?: '0');

        return $same ? new Literal($float) : self::of($digits);
    }

    /** 1.5e3 is 1500.0, of all its digits: a decimal, as PostgreSQL has it. */
    private static function shifted(string $whole, string $fraction, int $by): Literal
    {
        $digits = str_pad($whole . $fraction, strlen($whole) + $by, '0');
        $point = strlen($whole) + $by;
        $digits = $point < 1 ? str_repeat('0', 1 - $point) . $digits : $digits;
        $point = max($point, 1);

        return self::written((ltrim(substr($digits, 0, $point), '0') ?: '0') . '.' . (substr($digits, $point) ?: '0'));
    }

    /**
     * Of values one of which is taken, COALESCE(total, '0.50'): its numbers written as text are numbers if others are. The
     * rest is left as it is: COALESCE(total, 'none').
     *
     * @return list<Expression>
     */
    public static function among(Expression ...$values): array
    {
        return array_map(static function (Expression $value) use ($values): Expression {
            try {
                return self::beside($value, ...$values);
            } catch (InvalidArgumentException) {
                return $value;
            }
        }, array_values($values));
    }

    /** A text given for a number, total > '12.50', is a number; what is none is refused, or MySQL would compare with 0. */
    public static function beside(Expression $value, Expression ...$others): Expression
    {
        if (!$value instanceof Literal || !is_string($value->value) || $value->secret || $value->bytes || $value->written !== null
            || !in_array($value->type, [SqlType::String, ...self::TYPES], true)) {
            return $value;
        }

        foreach ($others as $other) {
            if (in_array($other->sqlType(), self::TYPES, true)) {
                return self::of($value->value, $other->sqlType());
            }
        }

        return $value;
    }
}
