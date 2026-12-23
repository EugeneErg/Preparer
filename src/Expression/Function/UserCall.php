<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Expression\OfColumn;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Schema\DbFunction;

/** A function of the database, called: $discount($orders->total, 10) (docs/routines.md). */
final readonly class UserCall extends FunctionCall implements OfColumn
{
    public function __construct(public DbFunction $function, Expression ...$arguments)
    {
        parent::__construct(...$arguments);
    }

    public function ofColumn(): ColumnType
    {
        return $this->function->returns->type;
    }

    public function sqlType(): SqlType
    {
        return $this->function->returns->type->sqlType();
    }

    public function identity(): string
    {
        return 'user#' . $this->function->schema . '.' . $this->function->name . '(' . $this->arguments->identity() . ')';
    }
}
