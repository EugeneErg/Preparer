<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

/** A value counted of others, of the same query: a function, an aggregate, a window function. */
interface Composed extends Expression
{
    /** @return list<Expression> */
    public function parts(): array;
}
