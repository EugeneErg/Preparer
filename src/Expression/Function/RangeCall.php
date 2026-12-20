<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\RangeOf;

/** A function giving a range (docs/ranges.md): a range built from its ends, and what ranges make of ranges. */
final readonly class RangeCall extends FunctionCall
{
    public function __construct(
        public Func $fn,
        public RangeOf $of,
        public ?string $option,
        Expression ...$arguments,
    ) {
        parent::__construct(...$arguments);
    }

    public function sqlType(): SqlType
    {
        return $this->of->multi ? SqlType::MultiRange : SqlType::Range;
    }

    public function identity(): string
    {
        return 'rangecall#' . $this->fn->value . ':' . $this->of->identity() . ($this->option === null ? '' : ':' . $this->option) . '(' . $this->arguments->identity() . ')';
    }
}
