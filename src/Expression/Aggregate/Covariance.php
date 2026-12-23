<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Aggregate;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Query\SelectQuery;

/**
 * CORR, COVAR_POP, COVAR_SAMP of the standard: how two values go together, over the rows that have both. CORR is from -1
 * to 1, NULL where one of them never changes.
 */
final readonly class Covariance extends Aggregate
{
    public const CORR = 'CORR';
    public const POPULATION = 'COVAR_POP';
    public const SAMPLE = 'COVAR_SAMP';

    public function __construct(SelectQuery $context, public string $function, Expression $value, public Expression $other, ?Expression $filter = null)
    {
        parent::__construct($context, $value, false, $filter);
    }

    public function parts(): array
    {
        return [...parent::parts(), $this->other];
    }

    public function sorted(): array
    {
        return [new Order($this->other)];
    }

    public function manner(): string
    {
        return $this->function;
    }

    public function sqlType(): SqlType
    {
        return SqlType::Float;
    }

    public function identity(): string
    {
        return parent::identity() . ' ' . $this->function . ' ' . $this->other->identity();
    }
}
