<?php

declare(strict_types=1);

namespace EugeneErg\Preparer;

use DateTimeInterface;
use EugeneErg\Preparer\Enum\Bounds;
use InvalidArgumentException;

/**
 * A range of values (docs/ranges.md): from $lower to $upper, its ends in or not as $bounds says; null — no end
 * there (and then that end is not in it). PostgreSQL's range types; in MySQL a JSON value of ours. A range of
 * integers or dates is written by the databases as [a, b): Range::of(1, 3, Bounds::Closed) reads back as
 * [1, 4) — the same integers.
 */
final readonly class Range
{
    private function __construct(
        public int|string|DateTimeInterface|null $lower,
        public int|string|DateTimeInterface|null $upper,
        public Bounds $bounds,
        public bool $empty,
    ) {
    }

    /** A decimal is given as a string, to keep its digits: Range::of('1.50', '2.75'). */
    public static function of(int|string|DateTimeInterface|null $lower, int|string|DateTimeInterface|null $upper, Bounds $bounds = Bounds::ClosedOpen): self
    {
        if ($lower !== null && $upper !== null && get_debug_type($lower) !== get_debug_type($upper)
            && !($lower instanceof DateTimeInterface && $upper instanceof DateTimeInterface)) {
            throw new InvalidArgumentException('The ends of a range are of one type: ' . get_debug_type($lower) . ' and ' . get_debug_type($upper) . '.');
        }

        // no end: never in the range, as the databases write it
        return new self($lower, $upper, Bounds::of($bounds->lowerIn() && $lower !== null, $bounds->upperIn() && $upper !== null), false);
    }

    /** The empty range: nothing in it; it has no ends — [3, 3) and [5, 5) are the same empty range. */
    public static function empty(): self
    {
        return new self(null, null, Bounds::ClosedOpen, true);
    }
}
