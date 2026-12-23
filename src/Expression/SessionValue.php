<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\SessionVariable;

/**
 * The value of a variable of the connection (docs/routines.md).
 *
 * @internal
 */
final readonly class SessionValue implements Expression, OfColumn
{
    public function __construct(public SessionVariable $variable)
    {
    }

    public function ofColumn(): ColumnType
    {
        return $this->variable->type->type;
    }

    public function sqlType(): SqlType
    {
        return $this->ofColumn()->sqlType();
    }

    public function identity(): string
    {
        return 'session#' . $this->variable->name;
    }
}
