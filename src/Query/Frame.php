<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Enum\Exclude;
use InvalidArgumentException;

/**
 * The rows around the current one a window function is counted over: ROWS — by their number, GROUPS — by the number of
 * groups of equal ones, RANGE — by how far the value of the order is. A bound: negative — before the row, 0 — at it,
 * positive — after it, null — the edge.
 *
 * @internal
 */
final readonly class Frame
{
    public const ROWS = 'ROWS';
    public const RANGE = 'RANGE';
    public const GROUPS = 'GROUPS';

    public function __construct(
        public string $kind,
        public int|float|Span|null $start,
        public int|float|Span|null $end,
        public ?Exclude $exclude = null,
    ) {
        if ($start === null || $end === null) {
            return;
        }

        $far = static fn (int|float|Span $bound): array => $bound instanceof Span ? [$bound->months, $bound->microseconds] : [0, $bound];

        // of months against days nothing is known here but the sides they are on
        if (self::side($start) > self::side($end) || self::side($start) === self::side($end) && self::comparable($start, $end) && $far($start) > $far($end)) {
            throw new InvalidArgumentException(sprintf('The frame starts (%s) after it ends (%s).', self::text($start), self::text($end)));
        }
    }

    /** -1 — before the row or from the edge there, 0 — at it, 1 — after it; of a bound that is not an edge. */
    public static function side(int|float|Span $bound): int
    {
        return $bound instanceof Span ? $bound->sign() : $bound <=> 0;
    }

    /** A distance by value, not an edge and not the row itself. */
    public function measured(): bool
    {
        return $this->start !== null && self::side($this->start) !== 0 || $this->end !== null && self::side($this->end) !== 0;
    }

    /** The row itself is among its rows, before anything is excluded. */
    public function holdsRow(): bool
    {
        return ($this->start === null || self::side($this->start) <= 0) && ($this->end === null || self::side($this->end) >= 0);
    }

    public function with(string $kind, int|float|Span|null $start, int|float|Span|null $end): self
    {
        return new self($kind, $start, $end, null);
    }

    public function identity(): string
    {
        return implode(' ', [$this->kind, self::text($this->start), self::text($this->end), $this->exclude->value ?? '']);
    }

    private static function comparable(int|float|Span $a, int|float|Span $b): bool
    {
        $family = static fn (int|float|Span $v): string => !$v instanceof Span ? 'number' : ($v->months === 0 ? 'time' : ($v->microseconds === 0 ? 'months' : 'both'));

        return $family($a) === $family($b) && $family($a) !== 'both';
    }

    private static function text(int|float|Span|null $bound): string
    {
        return $bound instanceof Span ? "$bound->months months $bound->microseconds microseconds" : var_export($bound, true);
    }
}
