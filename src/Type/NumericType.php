<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Expression\Function\Divide;
use EugeneErg\Preparer\Expression\Function\Greater;
use EugeneErg\Preparer\Expression\Function\GreaterOrEquals;
use EugeneErg\Preparer\Expression\Function\Less;
use EugeneErg\Preparer\Expression\Function\LessOrEquals;
use EugeneErg\Preparer\Expression\Function\Minus;
use EugeneErg\Preparer\Expression\Function\Plus;
use EugeneErg\Preparer\Expression\Function\Times;

final readonly class NumericType extends AbstractType
{
    public function plus(self|int|float $value): self
    {
        return new self(new Plus($this->expression, $this->operand($value)));
    }

    public function minus(self|int|float $value): self
    {
        return new self(new Minus($this->expression, $this->operand($value)));
    }

    public function times(self|int|float $value): self
    {
        return new self(new Times($this->expression, $this->operand($value)));
    }

    public function divide(self|int|float $value): self
    {
        return new self(new Divide($this->expression, $this->operand($value)));
    }

    public function greater(self|int|float $value): BooleanType
    {
        return new BooleanType(new Greater($this->expression, $this->operand($value)));
    }

    public function greaterOrEquals(self|int|float $value): BooleanType
    {
        return new BooleanType(new GreaterOrEquals($this->expression, $this->operand($value)));
    }

    public function less(self|int|float $value): BooleanType
    {
        return new BooleanType(new Less($this->expression, $this->operand($value)));
    }

    public function lessOrEquals(self|int|float $value): BooleanType
    {
        return new BooleanType(new LessOrEquals($this->expression, $this->operand($value)));
    }
}
