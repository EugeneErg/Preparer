<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Expression\OfColumn;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Schema\ColumnType;

/**
 * A value given to a function of the database, or returned by its body: of exactly this type. Put in by the compiler.
 *
 * @internal
 */
final readonly class FunctionValue extends FunctionCall implements OfColumn
{
    public function __construct(public ColumnType $type, Expression $value)
    {
        parent::__construct($value);
    }

    public function ofColumn(): ColumnType
    {
        return $this->type;
    }

    public function sqlType(): SqlType
    {
        return $this->type->sqlType();
    }

    public function identity(): string
    {
        return 'given#' . $this->type->kind->name . '(' . $this->arguments->identity() . ')';
    }
}
