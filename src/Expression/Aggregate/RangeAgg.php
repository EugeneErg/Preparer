<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Aggregate;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\RangeOf;
use EugeneErg\Preparer\Query\SelectQuery;

/**
 * RANGE_AGG(x) of PostgreSQL (docs/ranges.md): the multirange of the ranges, or multiranges, of the group;
 * NULL over no value.
 */
final readonly class RangeAgg extends Aggregate
{
    /** @param RangeOf $of what is aggregated: ranges, or multiranges */
    public function __construct(SelectQuery $context, Expression $value, public RangeOf $of, ?Expression $filter = null)
    {
        parent::__construct($context, $value, false, $filter);
    }

    public function sqlType(): SqlType
    {
        return SqlType::MultiRange;
    }

    public function identity(): string
    {
        return parent::identity() . ' ranges ' . $this->of->identity();
    }
}
