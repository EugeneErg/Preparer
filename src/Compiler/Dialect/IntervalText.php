<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use Closure;
use EugeneErg\Preparer\Enum\SqlType;

/**
 * An interval as JSON writes it (docs/arrays.md), the same in both dialects: ISO 8601 — P1Y2M for months,
 * PT26H3M4.5S for time (hours, not days: a day of ISO is one of a calendar, ours is 24 hours), P1Y2MT26H for
 * both; a minus before P when all of it is negative, and before each number of a part when the parts differ
 * in sign (P1MT-24H — "a month less a day"), as Java's Period and Duration write them.
 *
 * @internal
 */
final class IntervalText
{
    private const HOUR = '3600000000';
    private const MINUTE = '60000000';
    private const SECOND = '1000000';
    private const SHIFT = '100000000000000000000';

    /** What read() takes: ISO 8601 as write() gives it, a sign before P or before any number. */
    public const PATTERN = '^-{0,1}P([-]{0,1}[0-9]+Y){0,1}([-]{0,1}[0-9]+M){0,1}(T([-]{0,1}[0-9]+H){0,1}([-]{0,1}[0-9]+M){0,1}([-]{0,1}[0-9]+([.][0-9]{1,6}){0,1}S){0,1}){0,1}$';

    /**
     * The text of an interval of $family from its number (months, microseconds, or a mixed code).
     *
     * @param Closure(string): string $text a number as text
     * @param Closure(string): string $months a mixed code's months
     * @param Closure(string): string $time a mixed code's microseconds
     */
    public static function write(string $number, SqlType $family, Closure $text, Closure $months, Closure $time): string
    {
        [$m, $t] = match ($family) {
            SqlType::Months => [$number, '0'],
            SqlType::Duration => ['0', $number],
            default => [$months($number), $time($number)],
        };
        $one = "(CASE WHEN ($m) < 0 AND ($t) > 0 OR ($m) > 0 AND ($t) < 0 THEN 0 ELSE 1 END)"; // one sign for all
        $sign = static fn (string $part): string => "CASE WHEN $one = 0 AND ($part) < 0 THEN '-' ELSE '' END";
        $piece = static fn (string $value, string $part, string $unit): string
            => "CASE WHEN ($value) > 0 THEN CONCAT(" . $sign($part) . ', ' . $text($value) . ", '$unit') ELSE '' END";
        $a = "ABS($m)";
        $b = "ABS($t)";
        $whole = 'FLOOR(MOD(' . $b . ', ' . self::MINUTE . ') / ' . self::SECOND . ')';
        $fraction = 'MOD(' . $b . ', ' . self::SECOND . ')';
        $seconds = "CASE WHEN MOD($b, " . self::MINUTE . ') > 0 THEN CONCAT(' . $sign($t) . ', ' . $text($whole) . ", CASE WHEN $fraction > 0 THEN CONCAT('.', "
            . 'TRIM(TRAILING \'0\' FROM LPAD(' . $text($fraction) . ", 6, '0'))) ELSE '' END, 'S') ELSE '' END";
        $body = 'CONCAT(' . $piece("FLOOR($a / 12)", $m, 'Y') . ', ' . $piece("MOD($a, 12)", $m, 'M')
            . ", CASE WHEN $b > 0 THEN CONCAT('T', " . $piece("FLOOR($b / " . self::HOUR . ')', $t, 'H') . ', '
            . $piece('FLOOR(MOD(' . $b . ', ' . self::HOUR . ') / ' . self::MINUTE . ')', $t, 'M') . ", $seconds) ELSE '' END)";
        $zero = $family === SqlType::Months ? "'P0M'" : "'PT0S'";

        return "CASE WHEN ($number) IS NULL THEN NULL WHEN $a = 0 AND $b = 0 THEN $zero"
            . " ELSE CONCAT(CASE WHEN $one = 1 AND (($m) < 0 OR ($t) < 0) THEN '-' ELSE '' END, 'P', $body) END";
    }

    /**
     * The number of an interval of $family from its text: [the checks that fail it, the value]; the value is
     * read only past the checks. $find($text, $unit, $time) is the number before $unit (Y, M, H, S) in the
     * part before T, or after it when $time — NULL when there is none.
     *
     * @param Closure(string, string, bool): string $find
     * @param Closure(string): string $matches $text matches PATTERN
     * @return array{list<string>, string}
     */
    public static function read(string $text, SqlType $family, Closure $find, Closure $matches, string $numeric): array
    {
        $number = static fn (string $unit, bool $time): string => 'COALESCE(CAST(' . $find($text, $unit, $time) . " AS $numeric), 0)";
        $sign = "CASE WHEN SUBSTR($text, 1, 1) = '-' THEN -1 ELSE 1 END";
        $m = "($sign * (" . $number('Y', false) . ' * 12 + ' . $number('M', false) . '))';
        $t = "($sign * (" . $number('H', true) . ' * ' . self::HOUR . ' + ' . $number('M', true) . ' * ' . self::MINUTE
            . ' + ROUND(' . $number('S', true) . ' * ' . self::SECOND . ')))';
        $has = static fn (array $units): string => '(' . implode(' OR ', array_map(
            static fn (array $u): string => $find($text, $u[0], $u[1]) . ' IS NOT NULL',
            $units,
        )) . ')';
        $date = [['Y', false], ['M', false]];
        $clock = [['H', true], ['M', true], ['S', true]];
        $checks = [
            'NOT ' . $matches($text),
            // P alone, or a T with nothing after it, is no interval
            'NOT ' . $has([...$date, ...$clock]) . " OR $text LIKE '%T'",
        ];

        return match ($family) {
            SqlType::Months => [[...$checks, $has($clock)], $m],
            SqlType::Duration => [[...$checks, $has($date)], $t],
            default => [$checks, "($m * " . self::SHIFT . " + $t)"],
        };
    }
}
