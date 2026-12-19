<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Database;

use DateInterval;
use EugeneErg\Preparer\Enum\SqlType;
use InvalidArgumentException;

/**
 * Intervals of the SQL standard as numbers, the form they have in queries in both databases:
 * year-month — whole months, day-time — microseconds (a day is 24 hours). A DateInterval with both
 * months and days or time is neither; it is refused.
 *
 * @internal
 */
final class Intervals
{
    private const MICROSECONDS = ['d' => 86_400_000_000, 'h' => 3_600_000_000, 'i' => 60_000_000, 's' => 1_000_000];

    /** @return array{SqlType, int} the family and the number */
    public static function of(DateInterval $interval): array
    {
        $sign = $interval->invert === 1 ? -1 : 1;
        $months = $interval->y * 12 + $interval->m;
        $microseconds = $interval->d * self::MICROSECONDS['d'] + $interval->h * self::MICROSECONDS['h']
            + $interval->i * self::MICROSECONDS['i'] + $interval->s * self::MICROSECONDS['s'] + (int) round($interval->f * 1_000_000);

        if ($months !== 0 && $microseconds !== 0) {
            throw new InvalidArgumentException(sprintf(
                'An interval of months and of days or time at once is neither of the standard\'s intervals: %s. '
                    . 'Add them to a date one after the other.',
                self::text($interval),
            ));
        }

        return $microseconds !== 0 ? [SqlType::Duration, $sign * $microseconds] : [SqlType::Months, $sign * $months];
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

    private static function text(DateInterval $interval): string
    {
        return ($interval->invert === 1 ? '-' : '') . $interval->format('P%yY%mM%dDT%hH%iM%sS');
    }
}
