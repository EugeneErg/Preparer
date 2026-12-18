<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use EugeneErg\Preparer\Query\SelectQuery;

/**
 * One recursive query, shared by every occurrence (copy) of a Recursive.
 *
 * @internal
 */
final class RecursiveDefinition
{
    /** The step; set once, right after the Recursive it reads exists. */
    public SelectQuery $step;

    public function __construct(
        public readonly SelectQuery $query,
        public readonly bool $distinct,
        public readonly ?string $name,
    ) {
    }
}
