<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

/**
 * SEARCH of a recursive query: branch after branch or level after level, neighbours by these columns.
 *
 * @internal
 */
final readonly class TreeOrder
{
    /** @param non-empty-list<string> $by */
    public function __construct(public bool $depthFirst, public array $by)
    {
    }
}
