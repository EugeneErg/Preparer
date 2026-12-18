<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;

/**
 * A function of the common set (Func), written by each dialect so that it means the same.
 * $option: what the function needs besides values — a unit ('day'), a type to cast to.
 */
final readonly class Call extends FunctionCall
{
    public function __construct(
        public Func $fn,
        public SqlType $type,
        public ?string $option,
        Expression ...$arguments,
    ) {
        parent::__construct(...$arguments);
    }

    public function sqlType(): SqlType
    {
        return $this->type;
    }

    public function identity(): string
    {
        return 'call#' . $this->fn->value . ($this->option === null ? '' : ':' . $this->option) . '(' . $this->arguments->identity() . ')';
    }
}
