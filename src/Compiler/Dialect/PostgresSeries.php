<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use Closure;
use EugeneErg\Preparer\Query\Span;

/**
 * GENERATE_SERIES. Months are counted from the first date, not from the one before, and a day a month lacks fails: its own
 * goes January 31, February 28, March 28.
 *
 * @internal
 */
final class PostgresSeries
{
    /** @param Closure(Span): string $span */
    public static function of(string $from, string $to, int|Span $step, bool $days, string $alias, string $name, Closure $span): string
    {
        if (!$step instanceof Span) {
            return "generate_series($from, $to" . ($step === 1 ? '' : ", $step") . ") AS $alias ($name)";
        }

        $taken = static fn (string $value): string => $days ? "CAST($value AS date)" : $value;

        if ($step->months === 0) {
            $series = "generate_series(CAST($from AS timestamp), CAST($to AS timestamp), " . ($step->sign() < 0 ? '-' : '') . $span($step) . ')';

            return $days ? "LATERAL (SELECT {$taken('g.v')} AS $name FROM $series AS g (v)) AS $alias" : "$series AS $alias ($name)";
        }

        $size = abs($step->months);
        $forward = $step->months > 0;
        $month = static fn (string $d): string => "(EXTRACT(YEAR FROM $d) * 12 + EXTRACT(MONTH FROM $d))";
        [$first, $last] = $forward ? ['w.a', 'w.b'] : ['w.b', 'w.a'];
        $amount = "(k.n * $step->months)";

        return "LATERAL (SELECT {$taken(PostgresDates::addInterval('w.a',$amount,'month'))} AS $name FROM (SELECT CAST($from AS timestamp) AS a, CAST($to AS timestamp) AS b) AS w"
            . " CROSS JOIN LATERAL generate_series(0, CAST({$month($last)} - {$month($first)} AS integer) / $size) AS k (n)"
            . " WHERE (w.a + $amount * INTERVAL '1 month') " . ($forward ? '<=' : '>=') . " w.b) AS $alias";
    }
}
