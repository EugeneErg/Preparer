<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Aggregate;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Query\SelectQuery;

/**
 * JSON_ARRAYAGG(x ORDER BY …) of the standard: the values as a JSON array; NULLs are left out, or null with $nulls. NULL
 * over no rows, [] over NULLs only.
 */
final readonly class JsonArrayAgg extends Aggregate
{
    /** @param list<Order> $order */
    public function __construct(SelectQuery $context, Expression $value, public array $order = [], public bool $nulls = false, ?Expression $filter = null)
    {
        parent::__construct($context, $value, false, $filter);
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
        return $this->nulls ? 'nulls' : '';
    }

    public function sqlType(): SqlType
    {
        return SqlType::Json;
    }

    public function identity(): string
    {
        return parent::identity() . ($this->nulls ? ' nulls' : '') . ' order ' . implode(', ', array_map(static fn (Order $o): string => $o->identity(), $this->order));
    }
}
