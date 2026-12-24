<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\Func;
use LogicException;

/**
 * Bits of whole numbers (docs/functions.md, Bits). Here they are of BIGINT UNSIGNED: ~5 is 18446744073709551610, and
 * the sign is moved with the rest; read as signed, they are what they are in PostgreSQL.
 *
 * @internal
 */
final class MySqlBits
{
    /** @param bool $known how far a shift goes needs no check */
    public static function call(Func $fn, string $a, string $b, bool $known): string
    {
        return match ($fn) {
            Func::BitAnd => self::signed("$a & $b"),
            Func::BitOr => self::signed("$a | $b"),
            Func::BitXor => self::signed("$a ^ $b"),
            Func::BitNot => self::signed("~ $a"),
            Func::ShiftLeft => self::shift(self::signed("$a << $b"), $b, $known),
            // zeros come from the left: of a negative number, its other bits are moved
            Func::ShiftRight => self::shift("CASE WHEN $a < 0 THEN " . self::signed("~ (~ $a >> $b)") . ' ELSE ' . self::signed("$a >> $b") . ' END', $b, $known),
            default => throw new LogicException('Not of bits: ' . $fn->value),
        };
    }

    /** Over no values it is 0 there, and of BIT_AND every bit. */
    public static function aggregate(string $function, string $value): string
    {
        return "CASE WHEN COUNT($value) > 0 THEN " . self::signed("$function($value)") . ' END';
    }

    /** What a condition of a table reads back: XOR is # in our strings, and the bits are signed without being said. */
    public static function read(string $sql): string
    {
        return (string) preg_replace_callback('/\'(?:[^\'\\\\]|\\\\.)*+\'|`[^`]*+`|\^/s', static fn (array $m): string => $m[0] === '^' ? '#' : $m[0], $sql);
    }

    private static function signed(string $bits): string
    {
        return "CAST($bits AS SIGNED)";
    }

    private static function shift(string $shifted, string $by, bool $known): string
    {
        return $known ? $shifted : "CASE WHEN $by BETWEEN 0 AND 63 THEN $shifted WHEN $by IS NOT NULL THEN "
            . MySqlRefusal::fail("CONCAT('a shift is from 0 to 63 bits, not ', $by)", 'SIGNED') . ' END';
    }
}
