<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use Closure;

/**
 * diff() in months, quarters and years (docs/functions.md): the most whole months n with b + n months ≤ a,
 * by the same addition as plus() — so a month after January 31 (February 28) is 1 month after it.
 * Before b it is the same count with a minus. Months crossed (M) is the first guess; it is one too many
 * when b + M months has passed a.
 *
 * @internal
 */
final class WholeMonths
{
    /** @param Closure(string, string): string $add date + months */
    public static function sql(string $crossed, string $a, string $b, Closure $add, string $unit, string $divide): string
    {
        $months = "(CASE WHEN $a >= $b"
            . " THEN $crossed - CASE WHEN " . $add($b, $crossed) . " > $a THEN 1 ELSE 0 END"
            . " ELSE $crossed + CASE WHEN " . $add($a, "-$crossed") . " > $b THEN 1 ELSE 0 END END)";

        return match ($unit) {
            'quarter' => "($months $divide 3)", // whole division, toward zero
            'year' => "($months $divide 12)",
            default => $months,
        };
    }
}
