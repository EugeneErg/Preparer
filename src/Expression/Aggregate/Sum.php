<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Aggregate;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\SelectQuery;

/** Always numeric: PostgreSQL sums bigints (and COUNTs) into numeric. NULL over an empty set, as in SQL. */
final readonly class Sum extends Aggregate
{
    public function __construct(SelectQuery $context, Expression $value, bool $distinct = false)
    {
        parent::__construct($context, $value, $distinct);
    }

    public function sqlType(): SqlType
    {
        return SqlType::Numeric;
    }
}
