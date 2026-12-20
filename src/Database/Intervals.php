<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Database;

use DateInterval;
use EugeneErg\Preparer\Enum\SqlType;

/**
 * Intervals of the SQL standard as numbers, the form they have in queries in both databases:
 * year-month — whole months, day-time — microseconds (a day is 24 hours); one with both — a mixed
 * interval (docs/intervals.md) — months · 10²⁰ + microseconds.
 *
 * @internal
 */
final class Intervals
{
    private const MICROSECONDS = ['d' => 86_400_000_000, 'h' => 3_600_000_000, 'i' => 60_000_000, 's' => 1_000_000];

    /** @return array{SqlType, int|string} the family and the number: a mixed one as its code (a decimal string) */
    public static function of(DateInterval $interval): array
    {
        $sign = $interval->invert === 1 ? -1 : 1;
        $months = $interval->y * 12 + $interval->m;
        $microseconds = $interval->d * self::MICROSECONDS['d'] + $interval->h * self::MICROSECONDS['h']
            + $interval->i * self::MICROSECONDS['i'] + $interval->s * self::MICROSECONDS['s'] + (int) round($interval->f * 1_000_000);

        return match (true) {
            $months !== 0 && $microseconds !== 0 => [SqlType::Interval, self::code($sign * $months, $sign * $microseconds)],
            $microseconds !== 0 => [SqlType::Duration, $sign * $microseconds],
            default => [SqlType::Months, $sign * $months],
        };
    }

    /**
     * A number of one family as one of $to: months or microseconds into a mixed code; a mixed one, or one of the
     * other family, into months or microseconds only when it has nothing of the other part — else an error, not
     * a part dropped.
     */
    public static function convert(int|string $number, SqlType $from, SqlType $to): int|string
    {
        [$months, $microseconds] = match ($from) {
            SqlType::Months => [(int) $number, 0],
            SqlType::Duration => [0, (int) $number],
            default => self::decode((string) $number),
        };

        return match (true) {
            $to === SqlType::Interval => self::code($months, $microseconds),
            $to === SqlType::Months && $microseconds === 0 => $months,
            $to === SqlType::Duration && $months === 0 => $microseconds,
            default => throw new \InvalidArgumentException(sprintf('An interval of %d months and %d microseconds is not of %s (docs/intervals.md).', $months, $microseconds, $to->value)),
        };
    }

    /**
     * Months and microseconds as one number, the form a mixed interval has in queries: months · 10²⁰ + microseconds
     * (|microseconds| < 10²⁰ / 2, so both come back). Text, as it is past PHP's integers.
     */
    public static function code(int $months, int $microseconds): string
    {
        $big = (string) abs($months) . '00000000000000000000';
        $small = (string) abs($microseconds);
        $total = match (true) {
            $months === 0 => $microseconds < 0 ? '-' . $small : $small,
            $months > 0 === $microseconds >= 0 || $microseconds === 0 => ($months < 0 ? '-' : '') . self::add($big, $small),
            default => ($months < 0 ? '-' : '') . self::subtract($big, $small),
        };

        return $total === '-0' ? '0' : $total;
    }

    /** @return array{int, int} months and microseconds of code() */
    public static function decode(string $code): array
    {
        $negative = str_starts_with($code, '-');
        $digits = str_pad(ltrim($code, '+-'), 21, '0', STR_PAD_LEFT);
        $high = substr($digits, 0, -20);
        $low = substr($digits, -20);
        $sign = $negative ? -1 : 1;

        // the nearest whole number of 10²⁰: the rest is the time, below half of it either way
        return strcmp($low, '50000000000000000000') <= 0
            ? [$sign * (int) $high, $sign * (int) $low]
            : [$sign * ((int) $high + 1), -$sign * (int) self::subtract('100000000000000000000', $low)];
    }

    /** A mixed interval in PHP: one sign for all when both parts have it, otherwise each field its own sign. */
    public static function mixed(string $code): DateInterval
    {
        [$months, $microseconds] = self::decode($code);

        if ($months < 0 === $microseconds < 0) {
            $interval = self::duration(abs($microseconds));
            $interval->y = intdiv(abs($months), 12);
            $interval->m = abs($months) % 12;
            $interval->invert = $months < 0 ? 1 : 0;

            return $interval;
        }

        $time = self::duration($microseconds);
        $interval = self::months($months);
        $timeSign = $microseconds < 0 ? -1 : 1;
        $monthSign = $months < 0 ? -1 : 1;
        $interval->invert = 0;
        $interval->y *= $monthSign;
        $interval->m *= $monthSign;
        $interval->d = $timeSign * $time->d;
        $interval->h = $timeSign * $time->h;
        $interval->i = $timeSign * $time->i;
        $interval->s = $timeSign * $time->s;
        $interval->f = $timeSign * $time->f;

        return $interval;
    }

    /** Non-negative decimal texts. */
    private static function add(string $a, string $b): string
    {
        $a = strrev($a);
        $b = strrev($b);
        $out = '';
        $carry = 0;

        for ($i = 0, $n = max(strlen($a), strlen($b)); $i < $n; $i++) {
            $digit = (int) ($a[$i] ?? 0) + (int) ($b[$i] ?? 0) + $carry;
            $out .= $digit % 10;
            $carry = intdiv($digit, 10);
        }

        return ltrim(strrev($out . ($carry > 0 ? $carry : '')), '0') ?: '0';
    }

    /** $a − $b for non-negative decimal texts, $a ≥ $b. */
    private static function subtract(string $a, string $b): string
    {
        $a = strrev($a);
        $b = strrev($b);
        $out = '';
        $borrow = 0;

        for ($i = 0, $n = strlen($a); $i < $n; $i++) {
            $digit = (int) $a[$i] - (int) ($b[$i] ?? 0) - $borrow;
            $borrow = $digit < 0 ? 1 : 0;
            $out .= $digit + 10 * $borrow;
        }

        return ltrim(strrev($out), '0') ?: '0';
    }

    public static function months(int $months): DateInterval
    {
        $interval = new DateInterval(sprintf('P%dY%dM', intdiv(abs($months), 12), abs($months) % 12));
        $interval->invert = $months < 0 ? 1 : 0;

        return $interval;
    }

    public static function duration(int $microseconds): DateInterval
    {
        $rest = abs($microseconds);
        $parts = [];

        foreach (self::MICROSECONDS as $field => $size) {
            $parts[$field] = intdiv($rest, $size);
            $rest %= $size;
        }

        $interval = new DateInterval(sprintf('P%dDT%dH%dM%dS', $parts['d'], $parts['h'], $parts['i'], $parts['s']));
        $interval->f = $rest / 1_000_000;
        $interval->invert = $microseconds < 0 ? 1 : 0;

        return $interval;
    }

}
