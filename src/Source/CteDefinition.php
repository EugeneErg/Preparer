<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use EugeneErg\Preparer\Query\SelectQuery;

/**
 * One WITH entry, shared by every occurrence (copy) of a Cte.
 *
 * @internal
 */
final class CteDefinition
{
    public function __construct(
        /** The body, or the anchor of a recursive one. */
        public readonly SelectQuery $query,
        /** The recursive step; set once, right after the Cte it reads exists. */
        public ?SelectQuery $step,
        public readonly bool $distinct,
        public readonly ?string $name,
    ) {
    }

    public function isRecursive(): bool
    {
        return $this->step !== null;
    }
}
