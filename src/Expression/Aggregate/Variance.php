<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Aggregate;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Source\Rows;

/** VAR_SAMP: the variance of a sample, NULL over fewer than two rows; $population — VAR_POP, of all there is. */
final readonly class Variance extends Aggregate
{
    public function __construct(Rows $context, Expression $value, ?Expression $filter = null, public bool $population = false)
    {
        parent::__construct($context, $value, false, $filter);
    }

    public function manner(): string
    {
        return $this->population ? 'population' : '';
    }

    public function sqlType(): SqlType
    {
        return SqlType::Float;
    }

    public function identity(): string
    {
        return parent::identity() . ' ' . $this->manner();
    }
}
