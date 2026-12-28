<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

/**
 * Dates, intervals and what is between them.
 *
 * @internal
 */
final class PostgresDates
{
    /**
     * Dates made and cut (docs/functions.md): a time of its own clock everywhere, a date is its midnight.
     *
     * @param list<string> $args
     */
    public static function made(\EugeneErg\Preparer\Enum\Func $fn, ?string $option, array $args): string
    {
        $integers = array_map(static fn (string $n): string => "CAST($n AS integer)", array_slice($args, 0, 5));
        $a = $args[0] ?? '';

        return match ($fn) {
            \EugeneErg\Preparer\Enum\Func::MakeDate => 'CAST(MAKE_DATE(' . implode(', ', $integers) . ') AS timestamp)',
            \EugeneErg\Preparer\Enum\Func::MakeTimestamp => 'MAKE_TIMESTAMP(' . implode(', ', $integers) . ", CAST($args[5] AS double precision))",
            \EugeneErg\Preparer\Enum\Func::ToTimestamp => "TO_TIMESTAMP(CAST($a AS double precision))",
            \EugeneErg\Preparer\Enum\Func::LastDay => "CAST(DATE_TRUNC('month', $a) + INTERVAL '1 month' - INTERVAL '1 day' AS timestamp)",
            \EugeneErg\Preparer\Enum\Func::DateBin => "DATE_BIN($a * INTERVAL '1 microsecond', " . ($option === 'clock' ? "CAST($args[1] AS timestamp), CAST($args[2] AS timestamp)" : "$args[1], $args[2]") . ')',
            default => 'LOCALTIMESTAMP',
        };
    }

    /** A time of day moved, on around the clock. */
    public static function addTime(string $time, string $amount, string $unit): string
    {
        return "($time + $amount * INTERVAL '1 $unit')";
    }

    /** An interval of both: months · 10²⁰ + microseconds. */
    public const SHIFT = '100000000000000000000';

    /** The months of a mixed interval's number. */
    public static function intervalMonths(string $code): string
    {
        return "CAST(ROUND(CAST($code AS numeric) / " . self::SHIFT . ') AS integer)';
    }

    /** The microseconds of a mixed interval's number. */
    public static function intervalTime(string $code): string
    {
        return "CAST(CAST($code AS numeric) - ROUND(CAST($code AS numeric) / " . self::SHIFT . ') * ' . self::SHIFT . ' AS bigint)';
    }

    /** date + (months, time): months first going forward, time first going back — so it can be taken back (docs/intervals.md). */
    public static function addMixed(string $date, string $code): string
    {
        $time = static fn (string $d): string => "($d + iv.s * INTERVAL '1 microsecond')";

        return '(SELECT CASE WHEN iv.m >= 0 THEN ' . $time(self::addInterval($date, 'iv.m', 'month'))
            . ' ELSE ' . self::addInterval($time($date), 'iv.m', 'month') . ' END'
            . ' FROM (SELECT ' . self::intervalMonths($code) . ' AS m, ' . self::intervalTime($code) . ' AS s) AS iv)';
    }

    /** Days from $start to $months months after it ($months below 4800): a date written in the text. */
    public static function monthDays(string $start, string $months): string
    {
        return "(CAST(DATE '$start' + CAST($months AS integer) * INTERVAL '1 month' AS date) - DATE '$start')";
    }

    /** Whole months from $from to $to, the day kept (WholeMonths): an integer. */
    public static function months(string $from, string $to): string
    {
        return WholeMonths::months(
            $from,
            $to,
            static fn (string $a, string $b): string => "CAST((EXTRACT(YEAR FROM $b) * 12 + EXTRACT(MONTH FROM $b)) - (EXTRACT(YEAR FROM $a) * 12 + EXTRACT(MONTH FROM $a)) AS integer)",
            static fn (string $d): string => "($d - DATE_TRUNC('month', $d))",
            static fn (string $d): string => "EXTRACT(DAY FROM $d)",
            static fn (string $d, string $n): string => "($d + $n * INTERVAL '1 month')",
        );
    }

    /**
     * A date later by a number of units. Months keep the day, as the standard does: a day the month lacks
     * (January 31 + 1 month) fails instead of moving, so taking the months away again gives the date back.
     */
    public static function addInterval(string $date, string $amount, string $unit): string
    {
        $result = "($date + $amount * INTERVAL '" . match ($unit) {
            'quarter' => '3 month',
            default => '1 ' . $unit,
        } . "')";

        if (!in_array($unit, ['month', 'quarter', 'year'], true)) {
            return $result;
        }

        return "CASE WHEN EXTRACT(DAY FROM $result) = EXTRACT(DAY FROM $date) THEN $result"
            . " ELSE CAST('no such date: ' || to_char($date, 'YYYY-MM-DD') || ' + ' || CAST($amount AS text) || ' $unit' AS timestamp) END";
    }
}
