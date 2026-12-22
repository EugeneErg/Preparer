<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Enum\Func;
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

    /** 'true' or 'false', as PostgreSQL writes them, in both databases. */
    public function toString(): StringType
    {
        return new StringType(\EugeneErg\Preparer\Expression\Cast::of($this->expression, \EugeneErg\Preparer\Schema\ColumnType::text()));
    }
}
