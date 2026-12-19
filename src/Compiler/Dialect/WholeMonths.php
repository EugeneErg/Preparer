<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use Closure;

/**
 * Whole months between two dates (docs/intervals.md, choices Д and Ж): from an earlier date, the most n with
 * `from + n months` existing (the day kept) and not after `to`; before it, the same with a minus. So
 * from + n months, then the rest as time, gives `to` back. January 31 → February 28 is 0 months (28 days),
 * → March 31 is 2. Months crossed less one when `to` is earlier in its month is the first guess; when that
 * day is missing in its month (31, 30, 29 February) the month before has it.
 *
 * @internal
 */
final class WholeMonths
{
    /**
     * @param Closure(string, string): string $crossed month number of the second minus that of the first
     * @param Closure(string): string $offset the time since the start of the date's month
     * @param Closure(string): string $day the day of the month
     * @param Closure(string, string): string $add date + months, the day kept where the month has it
     */
    public static function months(string $from, string $to, Closure $crossed, Closure $offset, Closure $day, Closure $add): string
    {
        $forward = static function (string $a, string $b) use ($crossed, $offset, $day, $add): string {
            $guess = '(' . $crossed($a, $b) . ' - CASE WHEN ' . $offset($b) . ' < ' . $offset($a) . ' THEN 1 ELSE 0 END)';

            return 'CASE WHEN ' . $day($add($a, $guess)) . ' = ' . $day($a) . " THEN $guess ELSE $guess - 1 END";
        };

        return "(CASE WHEN $to >= $from THEN " . $forward($from, $to) . ' ELSE -(' . $forward($to, $from) . ') END)';
    }

    /** diff() in months, quarters, years: whole ones, toward zero. */
    public static function diff(string $months, string $unit, string $divide): string
    {
        return match ($unit) {
            'quarter' => "($months $divide 3)",
            'year' => "($months $divide 12)",
            default => $months,
        };
    }
}
