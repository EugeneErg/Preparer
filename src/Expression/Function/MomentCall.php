<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\OfColumn;
use EugeneErg\Preparer\Schema\ColumnType;

/** A function of the common set that gives a date and time, of which it is known whether it is a moment or a time on some clock. */
final readonly class MomentCall extends FunctionCall implements OfColumn
{
    public function __construct(public Func $fn, public bool $moment, public ?string $option, Expression ...$arguments)
    {
        parent::__construct(...$arguments);
    }

    public function ofColumn(): ColumnType
    {
        return ColumnType::dateTime($this->moment);
    }

    public function sqlType(): SqlType
    {
        return SqlType::DateTime;
    }

    public function identity(): string
    {
        return 'moment#' . $this->fn->value . ($this->moment ? '@' : ':') . $this->option . '(' . $this->arguments->identity() . ')';
    }
}
