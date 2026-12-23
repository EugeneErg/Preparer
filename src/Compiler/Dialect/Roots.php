<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

/**
 * The root of a degree by powers (docs/functions.md, Numbers).
 *
 * @internal
 */
final class Roots
{
    /**
     * An odd root of a negative number is negative, an even one fails. A whole root is whole: the power alone makes
     * 4.999999999999999 of 125.
     */
    public static function of(string $double, int $degree, string $fails): string
    {
        $root = "POWER(ABS($double), 1e0 / $degree)";
        $whole = "CASE WHEN POWER(ROUND($root), $degree) = ABS($double) THEN ROUND($root) ELSE $root END";

        return $degree % 2 === 1 ? "(SIGN($double) * $whole)" : "CASE WHEN $double < 0 THEN $fails ELSE $whole END";
    }
}
