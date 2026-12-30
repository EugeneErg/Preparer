<?php

declare(strict_types=1);

namespace Tests\Random;

/** A piece of a query written twice: in plain SQL, by which the answer is judged, and as this package has it. */
final readonly class Pair
{
    public function __construct(public string $plain, public string $ours)
    {
    }

    /** The same in both. */
    public static function same(string $sql): self
    {
        return new self($sql, $sql);
    }

    /** Pieces put into $format by sprintf(). */
    public static function of(string $format, self ...$pieces): self
    {
        return new self(
            vsprintf($format, array_map(static fn (self $p): string => $p->plain, $pieces)),
            vsprintf($format, array_map(static fn (self $p): string => $p->ours, $pieces)),
        );
    }
}
