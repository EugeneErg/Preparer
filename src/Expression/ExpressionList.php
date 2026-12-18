<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Collections\ImmutableList;

/** @extends ImmutableList<Expression> */
final readonly class ExpressionList extends ImmutableList
{
    protected const TYPE = Expression::class;

    public function identity(): string
    {
        return implode(',', $this->map(static fn (Expression $e): string => (string) $e->identity())->toArray());
    }
}
