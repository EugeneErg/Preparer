<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Expression\Function\AllOf;
use EugeneErg\Preparer\Expression\Function\AnyOf;
use EugeneErg\Preparer\Expression\Function\Not;

final readonly class BooleanType extends AbstractType
{
    public function and(self ...$values): self
    {
        return new self(new AllOf($this->expression, ...array_map(static fn (self $v) => $v->expression, $values)));
    }

    public function or(self ...$values): self
    {
        return new self(new AnyOf($this->expression, ...array_map(static fn (self $v) => $v->expression, $values)));
    }

    public function not(): self
    {
        return new self(new Not($this->expression));
    }
}
