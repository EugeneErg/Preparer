<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use Closure;

/**
 * Mixed intervals in SQL (docs/intervals.md), the same in both dialects: a number months · 10²⁰ + microseconds,
 * read once in a subquery.
 *
 * @internal
 */
final class IntervalOrder
{
    private const SHIFT = '100000000000000000000';

    private const DAY = '86400000000';

    /**
     * a < b, a <= b, a > b, a >= b: TRUE when so after any date, FALSE when after none, NULL when it depends on
     * the date. The difference Δ = (months, time) after a date d is the time plus the length of its months from
     * d, which lies between the shortest and the longest that many months can be: from February 1, 1697, and
     * from March, May or July 1, 1903 (the 400-year cycle — 4800 months, 146097 days — repeats past that).
     *
     * @param Closure(string, string): string $monthDays days from a date to that many months after it
     */
    public static function compare(string $op, string $a, string $b, string $type, Closure $monthDays): string
    {
        $strict = in_array($op, ['<', '>'], true);
        $delta = in_array($op, ['<', '<='], true) ? "($b) - ($a)" : "($a) - ($b)";
        $cycles = static fn (string $k): string => "146097 * FLOOR($k / 4800)";
        $least = static fn (string $k): string => '(' . $cycles($k) . ' + ' . $monthDays('1697-02-01', "MOD($k, 4800)") . ')';
        $most = static fn (string $k): string => '(' . $cycles($k) . ' + GREATEST(' . implode(', ', array_map(
            static fn (string $start): string => $monthDays($start, "MOD($k, 4800)"),
            ['1903-03-01', '1903-05-01', '1903-07-01'],
        )) . '))';

        return '(SELECT CASE WHEN q.lo ' . ($strict ? '>' : '>=') . ' 0 THEN TRUE WHEN q.hi ' . ($strict ? '<=' : '<') . ' 0 THEN FALSE END'
            . ' FROM (SELECT p.s + CASE WHEN p.m >= 0 THEN p.mn ELSE -p.mx END * ' . self::DAY . ' AS lo,'
            . ' p.s + CASE WHEN p.m >= 0 THEN p.mx ELSE -p.mn END * ' . self::DAY . ' AS hi'
            . ' FROM (SELECT o.m AS m, o.s AS s, ' . $least('ABS(o.m)') . ' AS mn, ' . $most('ABS(o.m)') . ' AS mx'
            . ' FROM (SELECT ROUND(i0.d / ' . self::SHIFT . ') AS m, i0.d - ROUND(i0.d / ' . self::SHIFT . ') * ' . self::SHIFT . ' AS s'
            . " FROM (SELECT CAST($delta AS $type) AS d) AS i0) AS o) AS p) AS q)";
    }

    /**
     * $to − $from as a mixed interval: whole months that keep the day and do not pass $to (WholeMonths), then the
     * time left; before $from, the same with a minus — so $from plus it gives $to back.
     *
     * @param Closure(string, string): string $months whole months from the first date to the second
     * @param Closure(string, string, string): string $time microseconds from the earlier date plus the months to the later
     */
    public static function period(string $from, string $to, Closure $months, Closure $time, string $type): string
    {
        return '(SELECT CASE WHEN w.back THEN -1 ELSE 1 END * (CAST(w.m AS ' . $type . ') * ' . self::SHIFT . ' + ' . $time('w.hi', 'w.lo', 'w.m') . ')'
            . ' FROM (SELECT v.lo AS lo, v.hi AS hi, v.back AS back, ' . $months('v.lo', 'v.hi') . ' AS m'
            . " FROM (SELECT CASE WHEN $to < $from THEN $to ELSE $from END AS lo, CASE WHEN $to < $from THEN $from ELSE $to END AS hi,"
            . " $to < $from AS back) AS v) AS w)";
    }
}
