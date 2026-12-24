<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

/**
 * UPDATE of several tables, or DELETE from several: each sees them all as they were before the statement.
 *
 * @internal
 */
final readonly class Several
{
    /** @param non-empty-list<Modify> $changes */
    public function __construct(public array $changes)
    {
    }
}
