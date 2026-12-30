<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\Func;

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

    /**
     * Dates made and cut (docs/functions.md), with a failure where MySQL gives NULL: a day the month lacks, a moment before 1970.
     *
     * @param list<string> $args
     */
    public static function made(Func $fn, ?string $option, array $args): string
    {
        $a = $args[0] ?? '';

        return match ($fn) {
            Func::MakeDate => self::make($args),
            Func::MakeTimestamp => self::make($args),
            Func::ToTimestamp => "CASE WHEN $a IS NOT NULL AND FROM_UNIXTIME(CAST($a AS DECIMAL(20, 6))) IS NULL THEN "
                . MySqlRefusal::when("CONCAT('MySQL knows moments from 1970 on only: ', $a)", 'DATETIME(6)') . " ELSE FROM_UNIXTIME(CAST($a AS DECIMAL(20, 6))) END",
            Func::LastDay => "CAST(LAST_DAY($a) AS DATETIME)",
            Func::DateBin => self::bin($a, $args[1] ?? '', $args[2] ?? '', $option),
            default => 'LOCALTIMESTAMP(6)',
        };
    }

    /** @param list<string> $args a year, a month, a day, and it may be an hour, a minute, seconds */
    private static function make(array $args): string
    {
        [$y, $m, $d] = array_map(static fn (string $n): string => "CAST($n AS SIGNED)", array_slice($args, 0, 3));
        $month = "CONCAT(LPAD($y, 4, '0'), '-', LPAD($m, 2, '0'), '-01')";
        $right = "$y BETWEEN 1 AND 9999 AND $m BETWEEN 1 AND 12 AND $d BETWEEN 1 AND DAY(LAST_DAY($month))";
        $made = "(CAST($month AS DATETIME(6)) + INTERVAL $d - 1 DAY)";

        if (isset($args[5])) {
            [$h, $i] = ["CAST($args[3] AS SIGNED)", "CAST($args[4] AS SIGNED)"];
            $s = "CAST($args[5] AS DECIMAL(20, 6))";
            $right .= " AND ($h BETWEEN 0 AND 23 AND $i BETWEEN 0 AND 59 AND $s BETWEEN 0 AND 60 OR $h = 24 AND $i = 0 AND $s = 0)";
            $made = "($made + INTERVAL (($h * 60 + $i) * 60 + $s) * 1000000 MICROSECOND)";
        }

        return 'CASE WHEN ' . implode(' OR ', array_map(static fn (string $n): string => "$n IS NULL", $args)) . " THEN NULL WHEN $right THEN $made ELSE "
            . MySqlRefusal::when("CONCAT_WS(' ', 'no such date:', " . implode(', ', $args) . ')', 'DATETIME(6)') . ' END';
    }

    /** The time since the beginning of its period taken away; of a moment by its seconds, the clocks may have been turned within the period. */
    private static function bin(string $length, string $date, string $from, ?string $option): string
    {
        $since = static fn (string $passed): string => "MOD(MOD($passed, $length) + $length, $length)";
        $seconds = static fn (string $d): string => "UNIX_TIMESTAMP($d)";
        $bin = $option === 'moment'
            ? "FROM_UNIXTIME({$seconds($date)} - {$since("CAST(({$seconds($date)} - {$seconds($from)}) * 1000000 AS SIGNED)")} / 1000000)"
            : "($date - INTERVAL {$since("TIMESTAMPDIFF(MICROSECOND, $from, $date)")} MICROSECOND)";

        return "CASE WHEN $length <= 0 THEN " . MySqlRefusal::when("CONCAT('a period is longer than nothing: ', $length)", 'DATETIME(6)') . " ELSE $bin END";
    }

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

    /** A time of day moved, on around the clock: as of some day, for TIME alone would go on to 24:30. */
    public static function addTime(string $time, string $amount, string $unit): string
    {
        return "CAST((TIMESTAMP('2000-01-01', $time) + INTERVAL $amount " . strtoupper($unit) . ') AS TIME(6))';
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
