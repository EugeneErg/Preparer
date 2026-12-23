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
