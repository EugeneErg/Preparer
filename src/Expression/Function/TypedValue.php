<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Schema\ColumnType;

/** A value and the type of the column it is written into, said by hand: Column::point()->value(Point::of(1, 2)). */
final readonly class TypedValue extends FunctionCall
{
    public function __construct(public ColumnType $column, Expression $value)
    {
        parent::__construct($value);
    }

    public function sqlType(): SqlType
    {
        return $this->column->sqlType();
    }

    public function identity(): string
    {
        return 'typed#' . md5(serialize($this->column)) . '(' . $this->arguments->toArray()[0]->identity() . ')';
    }
}
