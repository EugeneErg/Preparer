<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

/**
 * FLOOR and CEIL to digits after the point, or before it: no database has them (docs/functions.md, Numbers).
 *
 * @internal
 */
final class Digits
{
    public static function of(string $function, string $exact, int $digits): string
    {
        // times 0.01, not by 100: a quotient has digits of its own
        [$up, $down] = ['1' . str_repeat('0', abs($digits)), '0.' . str_repeat('0', max(0, abs($digits) - 1)) . '1'];

        return match (true) {
            $digits === 0 => "$function($exact)",
            $digits > 0 => "($function($exact * $up) * $down)",
            default => "($function($exact * $down) * $up)",
        };
    }
}
