<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\Func;
use LogicException;

/**
 * Bits of whole numbers (docs/functions.md, Bits).
 *
 * @internal
 */
final class PostgresBits
{
    /** @param bool $known how far a shift goes needs no check */
    public static function call(Func $fn, string $a, string $b, bool $known): string
    {
        return match ($fn) {
            Func::BitAnd => "($a & $b)",
            Func::BitOr => "($a | $b)",
            Func::BitXor => "($a # $b)",
            Func::BitNot => "(~ $a)",
            Func::ShiftLeft => self::shift('<<', $a, $b, $known),
            Func::ShiftRight => self::shift('>>', $a, $b, $known),
            default => throw new LogicException('Not of bits: ' . $fn->value),
        };
    }

    /** An integer has 32 bits, and by 64 it goes as by 0. */
    private static function shift(string $operator, string $a, string $by, bool $known): string
    {
        $shifted = "(CAST($a AS bigint) $operator CAST($by AS integer))";

        return $known ? $shifted
            : "CASE WHEN $by BETWEEN 0 AND 63 THEN $shifted WHEN $by IS NOT NULL THEN CAST('a shift is from 0 to 63 bits, not ' || $by AS bigint) END";
    }
}
