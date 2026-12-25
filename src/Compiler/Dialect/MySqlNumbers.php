<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use LogicException;

/**
 * Functions of numbers (docs/functions.md, Numbers). Of a number a function has no answer for MySQL gives NULL: it fails
 * here, as in PostgreSQL.
 *
 * @internal
 */
final class MySqlNumbers
{
    /**
     * Those MySQL has not: made so that they answer as PostgreSQL.
     *
     * @param list<string> $args
     */
    public static function counted(Func $fn, array $args): string
    {
        $whole = array_map(static fn (string $n): string => "CAST($n AS SIGNED)", $args);
        [$a, $b] = array_pad($whole, 2, '');

        return match ($fn) {
            Func::Pi => 'CAST(PI() AS DOUBLE)', // it is written with 6 digits otherwise
            Func::BitCount => "BIT_COUNT($a)",
            Func::ToHex => "LOWER(HEX($a))",
            Func::Gcd => self::gcd($a, $b),
            // of nothing and anything it is 0
            Func::Lcm => "CASE WHEN $a = 0 OR $b = 0 THEN $a * $b ELSE ABS($a DIV " . self::gcd($a, $b) . " * $b) END",
            Func::Factorial => "CASE WHEN $a IS NULL THEN NULL WHEN $a BETWEEN 0 AND 50 THEN"
                . " (WITH RECURSIVE f (n, v) AS (SELECT 0, CAST(1 AS DECIMAL(65, 0)) UNION ALL SELECT f.n + 1, f.v * (f.n + 1) FROM f WHERE f.n < $a) SELECT MAX(f.v) FROM f) ELSE "
                . MySqlRefusal::when("CONCAT('MySQL keeps the factorial of 0 to 50, not of ', $a)", 'DECIMAL(65, 0)') . ' END',
            Func::WidthBucket => self::bucket(...array_map(static fn (string $n): string => "CAST($n AS DECIMAL(50, 20))", array_slice($args, 0, 3)), ...[$whole[3]]),
            default => throw new LogicException('Not counted: ' . $fn->value),
        };
    }

    /** By Euclid: the remainder instead of the greater, until nothing remains. */
    private static function gcd(string $a, string $b): string
    {
        return "(WITH RECURSIVE g (a, b) AS (SELECT ABS($a), ABS($b) UNION ALL SELECT g.b, g.a % g.b FROM g WHERE g.b <> 0) SELECT g.a FROM g WHERE g.b = 0)";
    }

    /** Whole division, that a part is not rounded up to the next one. */
    private static function bucket(string $x, string $low, string $high, string $count): string
    {
        $part = static fn (string $from, string $to): string => "(($from - $to) * $count)";

        return "CASE WHEN $x IS NULL OR $low IS NULL OR $high IS NULL OR $count IS NULL THEN NULL"
            . " WHEN $count < 1 OR $low = $high THEN " . MySqlRefusal::when("CONCAT_WS(' ', 'no parts from', $low, 'to', $high, 'by', $count)", 'SIGNED')
            . " WHEN $low < $high THEN CASE WHEN $x < $low THEN 0 WHEN $x >= $high THEN $count + 1 ELSE {$part($x, $low)} DIV ($high - $low) + 1 END"
            . " ELSE CASE WHEN $x > $low THEN 0 WHEN $x <= $high THEN $count + 1 ELSE {$part($low, $x)} DIV ($low - $high) + 1 END END";
    }

    /** @param list<string> $args */
    public static function call(Func $fn, ?string $option, array $args, ?SqlType $type): string
    {
        $a = $args[0];
        $b = $args[1] ?? '';
        $name = strtoupper($fn->value);

        return match ($fn) {
            Func::Sin, Func::Cos, Func::Tan, Func::Atan, Func::Degrees, Func::Radians, Func::Exp => "$name($a)",
            Func::Atan2 => "ATAN2($a, $b)",
            Func::Asin, Func::Acos, Func::Ln, Func::Sqrt => self::checked("$name($a)", $name, $a),
            // LOG(10, 1000) is 2.9999999999999996 there
            Func::Log => self::checked("CASE $a WHEN 10 THEN LOG10($b) WHEN 2 THEN LOG2($b) ELSE LOG($a, $b) END", 'LOG', $a, $b),
            Func::Root => Roots::of("CAST($a AS DOUBLE)", (int) $option, MySqlRefusal::fail("CONCAT('cannot take an even root of a negative number: ', $a, LEFT(RAND(), 0))", 'DOUBLE')),
            Func::Round => 'ROUND(' . self::exact($a, $type) . ($b === '' ? '' : ", $b") . ')',
            Func::Truncate => 'TRUNCATE(' . self::exact($a, $type) . ', ' . $option . ')',
            Func::Floor, Func::Ceil => Digits::of($name, self::exact($a, $type), (int) $option),
            default => throw new LogicException('Not a function of numbers: ' . $fn->value),
        };
    }

    /** By 0 it is NULL there: it fails here, as the standard has it. Its answer has 4 digits more than the dividend: 2 / 3 is 0.6667. */
    public static function divide(string $left, string $right, bool $known): string
    {
        $quotient = self::precise($left) . " / $right";

        return $known ? $quotient : self::notByZero($quotient, $left, $right);
    }

    public static function remainder(string $left, string $right, bool $known): string
    {
        return $known ? "MOD($left, $right)" : self::notByZero("MOD($left, $right)", $left, $right);
    }

    /** a / b as it was written: its digits are of divide(). */
    public static function read(string $sql): string
    {
        return (string) preg_replace('/ \* 1\.0{30}(?!\d)/', '', $sql);
    }

    /** What AVG is of, for the same digits. */
    public static function averaged(string $value): string
    {
        return self::precise(preg_match('/^[`\w.?]+$/', $value) === 1 ? $value : "($value)");
    }

    /** With 30 digits after the point, a double as it is. */
    private static function precise(string $value): string
    {
        return $value . ' * 1.' . str_repeat('0', 30);
    }

    private static function notByZero(string $value, string $left, string $right): string
    {
        // computed where it is reached, not beforehand; RAND() has no place in a generated column
        $late = 'LEFT(' . (str_contains($right, '`') ? $right : (str_contains($left, '`') ? $left : 'RAND()')) . ', 0)';

        return "COALESCE($value, CASE WHEN $left IS NOT NULL AND $right IS NOT NULL THEN " . MySqlRefusal::fail("CONCAT('division by zero', $late)", 'DECIMAL(1, 0)') . ' END)';
    }

    private static function checked(string $value, string $name, string ...$of): string
    {
        return "COALESCE($value, CASE WHEN " . implode(' AND ', array_map(static fn (string $x): string => "$x IS NOT NULL", $of)) . ' THEN '
            . MySqlRefusal::fail("CONCAT('cannot take $name of ', " . implode(", ', ', ", $of) . ')', 'DOUBLE') . ' END)';
    }

    /** A double as the decimal it is written as: 2.3 * 100 is 229.99… of doubles, and a half is rounded to the even one. */
    private static function exact(string $a, ?SqlType $type): string
    {
        return $type !== SqlType::Float ? $a : "CASE WHEN ABS($a) < 1e35 THEN CAST($a AS DECIMAL(65, 30)) WHEN $a IS NOT NULL THEN "
            . MySqlRefusal::fail("CONCAT('numeric value out of range: ', $a, LEFT(RAND(), 0))", 'DECIMAL(65, 30)') . ' END';
    }
}
