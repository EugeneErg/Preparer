<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\ArrayOf;
use EugeneErg\Preparer\Expression\Expression;

/** A function of the common set whose result is an array of what $of says (concatenation, trimming, a cast). */
final readonly class ArrayCall extends FunctionCall
{
    public function __construct(
        public Func $fn,
        public ArrayOf $of,
        public ?string $option,
        Expression ...$arguments,
    ) {
        parent::__construct(...$arguments);
    }

    public function sqlType(): SqlType
    {
        return SqlType::Array;
    }

    public function identity(): string
    {
        return 'arraycall#' . $this->fn->value . ':' . $this->of->identity() . ($this->option === null ? '' : ':' . $this->option) . '(' . $this->arguments->identity() . ')';
    }
}
