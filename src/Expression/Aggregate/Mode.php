<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Aggregate;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Query\SelectQuery;

/** MODE() WITHIN GROUP (ORDER BY x): the most frequent value, NULLs skipped; of several as frequent, the first by the order. */
final readonly class Mode extends Aggregate
{
    public function __construct(SelectQuery $context, public Order $order, ?Expression $filter = null)
    {
        parent::__construct($context, $order->value, false, $filter);
    }

    public function sorted(): array
    {
        return [$this->order];
    }

    public function sqlType(): SqlType
    {
        return $this->order->value->sqlType();
    }

    public function identity(): string
    {
        return parent::identity() . ' order ' . $this->order->identity();
    }
}
