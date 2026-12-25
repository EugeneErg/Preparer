<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Aggregate;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Source\Rows;

/** COUNT(*) without a value, COUNT(value) / COUNT(DISTINCT value, …) with it. 0 over an empty set. */
final readonly class Count extends Aggregate
{
    /** @param list<Expression> $others of COUNT(DISTINCT a, b): b; a row where one of them is NULL is not counted */
    public function __construct(Rows $context, ?Expression $value = null, bool $distinct = false, ?Expression $filter = null, public array $others = [])
    {
        if ($others !== [] && !$distinct) {
            throw new \InvalidArgumentException('COUNT takes one value; of several the different ones are counted: COUNT(DISTINCT a, b), ->count([$a, $b], distinct: true).');
        }

        parent::__construct($context, $value, $distinct, $filter);
    }

    public function parts(): array
    {
        return [...parent::parts(), ...$this->others];
    }

    public function sorted(): array
    {
        return array_map(static fn (Expression $e): Order => new Order($e), $this->others);
    }

    public function sqlType(): SqlType
    {
        return SqlType::Integer;
    }

    public function identity(): string
    {
        return parent::identity() . implode('', array_map(static fn (Expression $e): string => ' and ' . $e->identity(), $this->others));
    }
}
