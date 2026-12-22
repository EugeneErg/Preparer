<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Aggregate;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\ArrayOf;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Query\SelectQuery;

/**
 * ARRAY_AGG(x ORDER BY …) of the standard (docs/arrays.md): the values as an array, in the given order,
 * NULLs among them; NULL over no rows.
 */
final readonly class ArrayAgg extends Aggregate
{
    /** @param list<Order> $order */
    public function __construct(
        SelectQuery $context,
        Expression $value,
        public ArrayOf $of,
        public array $order = [],
        bool $distinct = false,
        ?Expression $filter = null,
    ) {
        parent::__construct($context, $value, $distinct, $filter);
    }

    public function parts(): array
    {
        return [...parent::parts(), ...array_map(static fn (Order $o): Expression => $o->value, $this->order)];
    }

    public function sorted(): array
    {
        return $this->order;
    }

    public function sqlType(): SqlType
    {
        return SqlType::Array;
    }

    public function identity(): string
    {
        return parent::identity() . ' array ' . $this->of->identity() . ' order ' . implode(', ', array_map(
            static fn (Order $o): string => $o->identity(),
            $this->order,
        ));
    }
}
