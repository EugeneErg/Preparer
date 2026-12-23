<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

/**
 * Indexes made together. What a kind of them needs around it is said once for all: a setting saved, and put back.
 *
 * @internal
 */
final readonly class IndexSet
{
    /** @var list<string> */
    public array $before;

    /** @var list<string> */
    public array $after;

    /** @param list<IndexText> $made */
    public function __construct(public array $made)
    {
        $this->before = array_values(array_unique(array_merge(...array_map(static fn (IndexText $i): array => $i->before, $made))));
        $this->after = array_values(array_unique(array_merge(...array_map(static fn (IndexText $i): array => $i->after, $made))));
    }
}
