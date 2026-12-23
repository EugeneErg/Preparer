<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Expression\OfColumn;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Schema\ColumnType;

/**
 * A value on its way into a column whose dialect keeps it in another form (bits in PostgreSQL: a number
 * cast to bit(n); a MAC address in MySQL: one spelling). Put in by the compiler, not by hand.
 *
 * @internal
 */
final readonly class ColumnValue extends FunctionCall implements OfColumn
{
    public function __construct(public ColumnType $column, Expression $value)
    {
        parent::__construct($value);
    }

    public function ofColumn(): ColumnType
    {
        return $this->column;
    }

    public function sqlType(): SqlType
    {
        return $this->column->sqlType();
    }

    public function identity(): string
    {
        return 'into#' . $this->column->kind->name . '(' . $this->arguments->toArray()[0]->identity() . ')';
    }
}
