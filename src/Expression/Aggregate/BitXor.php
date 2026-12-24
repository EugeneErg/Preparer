<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Aggregate;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\SelectQuery;

/** The bits that an odd number of values has; NULL over an empty set. */
final readonly class BitXor extends Aggregate
{
    public function __construct(SelectQuery $context, Expression $value, ?Expression $filter = null)
    {
        parent::__construct($context, $value, false, $filter);
    }

    public function sqlType(): SqlType
    {
        return SqlType::Integer;
    }
}
