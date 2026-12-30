<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Composed;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\ExpressionList;

/**
 * A function is an object: it knows its arguments and its result type.
 * The compiler of each dialect renders it by class.
 */
abstract readonly class FunctionCall implements Composed
{
    public ExpressionList $arguments;

    public function __construct(Expression ...$arguments)
    {
        $this->arguments = ExpressionList::fromIterable($arguments);
    }

    public function parts(): array
    {
        return $this->arguments->toArray();
    }

    abstract public function sqlType(): SqlType;

    public function identity(): string
    {
        return static::class . '(' . $this->arguments->identity() . ')';
    }
}
