<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;


/**
 * One recursive query, shared by every occurrence (copy) of a Recursive.
 *
 * @internal
 */
final class RecursiveDefinition
{
    /** The step; set once, right after the Recursive it reads exists. */
    public Rows $step;

    public function __construct(
        public readonly Rows $query,
        public readonly bool $distinct,
        public readonly ?string $name,
    ) {
    }
}
