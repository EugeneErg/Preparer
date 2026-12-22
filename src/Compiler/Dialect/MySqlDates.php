<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

/**
 * Dates, intervals and what is between them.
 *
 * @internal
 */
final class MySqlDates
{
    /** An interval of both: months · 10²⁰ + microseconds. */
    public const SHIFT = '100000000000000000000';

    /** The bounds of an interval column, which mark it as one (the standard's YEAR(4) TO MONTH, DAY(8) TO SECOND(6)). */
    public const MONTHS = 119999;

    public const MICROSECONDS = 8639999999999999999;

    /** A mixed interval's text: months, then seconds to the microsecond. */
    public const INTERVAL_TEXT = '^-?[0-9]+ -?[0-9]+[.][0-9]{6}$';

    /** The months of a mixed interval's number. */
    public static function intervalMonths(string $code): string
    {
        // exact: a parameter would otherwise be read as a float
        return "CAST(ROUND(CAST($code AS DECIMAL(65, 0)) / " . self::SHIFT . ') AS SIGNED)';
    }

    /** The microseconds of a mixed interval's number. */
    public static function intervalTime(string $code): string
    {
        return "CAST(CAST($code AS DECIMAL(65, 0)) - ROUND(CAST($code AS DECIMAL(65, 0)) / " . self::SHIFT . ') * ' . self::SHIFT . ' AS SIGNED)';
    }

    /*
     * A derived table's values taken from the row outside are each a subquery of their own, as in MySqlArrays:
     * MySQL 8.0 refuses a column of the outer row read both there and in a derived table further down
     * ("Reference … not supported (forward reference in item list)").
     */

    /** date + (months, time): months first going forward, time first going back — so it can be taken back (docs/intervals.md). */
    public static function addMixed(string $date, string $code): string
    {
        $time = static fn (string $d): string => "($d + INTERVAL iv.s MICROSECOND)";

        return '(SELECT CASE WHEN iv.m >= 0 THEN ' . $time(self::addInterval($date, 'iv.m', 'month'))
            . ' ELSE ' . self::addInterval($time($date), 'iv.m', 'month') . ' END'
            . ' FROM (SELECT (SELECT ' . self::intervalMonths($code) . ') AS m, (SELECT ' . self::intervalTime($code) . ') AS s) AS iv)';
    }

    /** Days from $start to $months months after it ($months below 4800): a date written in the text. */
    public static function monthDays(string $start, string $months): string
    {
        return "DATEDIFF(DATE '$start' + INTERVAL $months MONTH, DATE '$start')";
    }

    /** Whole months from $from to $to, the day kept (WholeMonths): an integer. */
    public static function months(string $from, string $to): string
    {
        return WholeMonths::months(
            $from,
            $to,
            static fn (string $a, string $b): string => "((YEAR($b) * 12 + MONTH($b)) - (YEAR($a) * 12 + MONTH($a)))",
            static fn (string $d): string => "TIMESTAMPDIFF(MICROSECOND, DATE_FORMAT($d, '%Y-%m-01'), $d)",
            static fn (string $d): string => "DAY($d)",
            static fn (string $d, string $n): string => "($d + INTERVAL $n MONTH)",
        );
    }

    /**
     * A date later by a number of units. Months keep the day, as the standard does: a day the month lacks
     * (January 31 + 1 month) fails instead of moving to the last day, so taking the months away gives the date back.
     */
    public static function addInterval(string $date, string $amount, string $unit): string
    {
        $result = "($date + INTERVAL $amount " . strtoupper($unit) . ')';

        if (!in_array($unit, ['month', 'quarter', 'year'], true)) {
            return $result;
        }

        return "CASE WHEN DAY($result) = DAY($date) THEN $result ELSE "
            . "CAST(UUID_TO_BIN(CONCAT('no such date: ', DATE_FORMAT($date, '%Y-%m-%d'), ' + ', $amount, ' $unit')) AS DATETIME) END";
    }
}
