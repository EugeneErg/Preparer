<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Aggregate;

use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\SelectQuery;

/**
 * An aggregate over the rows of $context — the query it was called on (docs/placement.md, Р1).
 * Over an empty set: COUNT is 0, the others are NULL (П6).
 */
abstract readonly class Aggregate implements Expression
{
    public function __construct(
        public SelectQuery $context,
        public ?Expression $value = null,
        public bool $distinct = false,
    ) {
    }

    public function identity(): string
    {
        return static::class . '#' . spl_object_id($this->context)
            . '(' . ($this->distinct ? 'distinct ' : '') . ($this->value?->identity() ?? '*') . ')';
    }
}
