<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Aggregate;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Query\SelectQuery;

/**
 * The values joined by a separator, in the given order (NULLs skipped); NULL over no rows.
 * STRING_AGG in PostgreSQL, GROUP_CONCAT in MySQL — without its default limit of 1024 bytes.
 */
final readonly class StringAgg extends Aggregate
{
    /** @param list<Order> $order */
    public function __construct(
        SelectQuery $context,
        Expression $value,
        public string $separator,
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

    public function manner(): string
    {
        return $this->separator;
    }

    public function sqlType(): SqlType
    {
        return SqlType::String;
    }

    public function identity(): string
    {
        return parent::identity() . ' sep ' . var_export($this->separator, true) . ' order ' . implode(', ', array_map(
            static fn (Order $o): string => $o->identity(),
            $this->order,
        ));
    }
}
