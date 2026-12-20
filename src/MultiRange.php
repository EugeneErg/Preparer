<?php

declare(strict_types=1);

namespace EugeneErg\Preparer;

/**
 * Ranges apart (docs/ranges.md): PostgreSQL's multirange types; in MySQL a JSON array of ours. Written as given,
 * read back as the databases keep it — the ranges in order, the ones that overlap or meet joined, the empty
 * ones gone: MultiRange::of(Range::of(5, 8), Range::of(1, 3), Range::of(3, 4)) reads back as {[1,4), [5,8)}.
 */
final readonly class MultiRange
{
    /** @param list<Range> $ranges */
    private function __construct(public array $ranges)
    {
    }

    public static function of(Range ...$ranges): self
    {
        return new self(array_values($ranges));
    }

    /** No range: {}. */
    public static function empty(): self
    {
        return new self([]);
    }
}
