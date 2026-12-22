<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use DateInterval;
use EugeneErg\Preparer\Database\Intervals;
use EugeneErg\Preparer\Enum\SqlType;
use InvalidArgumentException;

/**
 * How far in time a frame's bound is from the row: before it (negative) or after it.
 *
 * @internal
 */
final readonly class Span
{
    public function __construct(public int $months, public int $microseconds)
    {
        if ($months < 0 && $microseconds > 0 || $months > 0 && $microseconds < 0) {
            throw new InvalidArgumentException('A bound of a frame is before the row or after it, not both: its months and time have different signs.');
        }
    }

    public static function of(DateInterval $interval): self
    {
        [$type, $number] = Intervals::of($interval);

        return match ($type) {
            SqlType::Months => new self((int) $number, 0),
            SqlType::Duration => new self(0, (int) $number),
            default => new self(...Intervals::decode((string) $number)),
        };
    }

    /** -1 — before the row, 0 — at it, 1 — after it. */
    public function sign(): int
    {
        return $this->months <=> 0 ?: $this->microseconds <=> 0;
    }

    /**
     * The time in the largest unit that holds it whole.
     *
     * @return array{int, string}
     */
    public function time(): array
    {
        $time = abs($this->microseconds);

        foreach (['DAY' => 86_400_000_000, 'HOUR' => 3_600_000_000, 'MINUTE' => 60_000_000, 'SECOND' => 1_000_000] as $unit => $of) {
            if ($time % $of === 0) {
                return [intdiv($time, $of), $unit];
            }
        }

        return [$time, 'MICROSECOND'];
    }
}
