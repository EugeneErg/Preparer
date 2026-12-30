<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Aggregate;

use EugeneErg\Preparer\Expression\Composed;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Source\Rows;

/**
 * An aggregate over the rows of $context — the query it was called on (docs/placement.md, Р1).
 * Over an empty set: COUNT is 0, the others are NULL (П6).
 */
abstract readonly class Aggregate implements Composed
{
    public function __construct(
        public Rows $context,
        public ?Expression $value = null,
        public bool $distinct = false,
        /** Only the rows where it holds: FILTER (WHERE …), or CASE inside the aggregate where there is none. */
        public ?Expression $filter = null,
    ) {
    }

    /** @return list<Expression> what it reads besides its query: the value, the filter, the order */
    public function parts(): array
    {
        return array_values(array_filter([$this->value, $this->filter]));
    }

    /** @return list<Order> what stands beside its value: the order of its rows, the key of a JSON object */
    public function sorted(): array
    {
        return [];
    }

    /** What tells it from another over the same values: a fraction, a separator. */
    public function manner(): string
    {
        return '';
    }

    public function identity(): string
    {
        return static::class . '#' . spl_object_id($this->context)
            . '(' . ($this->distinct ? 'distinct ' : '') . ($this->value?->identity() ?? '*') . ')'
            . ($this->filter === null ? '' : ' filter ' . $this->filter->identity());
    }
}
