<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Aggregate;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Query\SelectQuery;

/** JSON_OBJECTAGG(key VALUE x) of the standard: a JSON object of the rows, NULL values as null; NULL over no rows. */
final readonly class JsonObjectAgg extends Aggregate
{
    public function __construct(SelectQuery $context, public Expression $key, Expression $value, ?Expression $filter = null)
    {
        parent::__construct($context, $value, false, $filter);
    }

    public function parts(): array
    {
        return [...parent::parts(), $this->key];
    }

    /** The key: placed beside the value, as an order is. */
    public function sorted(): array
    {
        return [new Order($this->key)];
    }

    public function sqlType(): SqlType
    {
        return SqlType::Json;
    }

    public function identity(): string
    {
        return parent::identity() . ' key ' . $this->key->identity();
    }
}
