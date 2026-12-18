<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Aggregate;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\SelectQuery;

/**
 * COUNT over the rows of $context — the query the aggregate was called on (docs/placement.md, Р1).
 * Over an empty set it is 0, not NULL (П6).
 */
final readonly class Count implements Expression
{
    public function __construct(
        public SelectQuery $context,
        public ?Expression $value = null,
        public bool $distinct = false,
    ) {
    }

    public function sqlType(): SqlType
    {
        return SqlType::Integer;
    }

    public function identity(): string
    {
        return 'count#' . spl_object_id($this->context)
            . '(' . ($this->distinct ? 'distinct ' : '') . ($this->value?->identity() ?? '*') . ')';
    }
}
