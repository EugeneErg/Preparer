<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Aggregate;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\SelectQuery;

/** NULL over an empty set, as in SQL. */
final readonly class Avg extends Aggregate
{
    public function __construct(SelectQuery $context, Expression $value, bool $distinct = false, ?Expression $filter = null)
    {
        parent::__construct($context, $value, $distinct, $filter);
    }

    public function sqlType(): SqlType
    {
        return SqlType::Numeric;
    }
}
