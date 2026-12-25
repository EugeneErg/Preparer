<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\Func;
use LogicException;

/**
 * Functions of numbers (docs/functions.md, Numbers).
 *
 * @internal
 */
final class PostgresNumbers
{
    /** @param list<string> $args */
    public static function counted(Func $fn, array $args): string
    {
        $whole = array_map(static fn (string $n): string => "CAST($n AS bigint)", $args);

        return match ($fn) {
            Func::Pi => 'PI()',
            Func::BitCount => "BIT_COUNT(CAST($whole[0] AS bit(64)))",
            // two of them, of double and of numeric: a parameter says neither
            Func::WidthBucket => 'WIDTH_BUCKET(' . implode(', ', array_map(static fn (string $n): string => "CAST($n AS numeric)", array_slice($args, 0, 3))) . ", CAST($args[3] AS integer))",
            default => strtoupper($fn->value) . '(' . implode(', ', $whole) . ')',
        };
    }

    /** @param list<string> $args */
    public static function call(Func $fn, ?string $option, array $args): string
    {
        $a = $args[0];
        $b = $args[1] ?? '';
        $double = static fn (string $x): string => "CAST($x AS double precision)";

        return match ($fn) {
            Func::Sin, Func::Cos, Func::Tan, Func::Asin, Func::Acos, Func::Atan, Func::Degrees, Func::Radians, Func::Ln, Func::Exp => strtoupper($fn->value) . '(' . $double($a) . ')',
            Func::Atan2 => 'ATAN2(' . $double($a) . ', ' . $double($b) . ')',
            // of any base it is of numeric only
            Func::Log => $double("LOG(CAST($a AS numeric), CAST($b AS numeric))"),
            Func::Root => $option === '3' ? 'CBRT(' . $double($a) . ')' : Roots::of($double($a), (int) $option, "CAST('cannot take an even root of a negative number: ' || $a AS double precision)"),
            // round(double, n) does not exist, and round(double) goes to the even one: by numeric, halves away from zero
            Func::Round => "ROUND(CAST($a AS numeric)" . ($b === '' ? '' : ", $b") . ')',
            Func::Truncate => "TRUNC(CAST($a AS numeric)" . ($option === '0' ? '' : ", $option") . ')',
            Func::Floor, Func::Ceil => Digits::of(strtoupper($fn->value), "CAST($a AS numeric)", (int) $option),
            default => throw new LogicException('Not a function of numbers: ' . $fn->value),
        };
    }
}
