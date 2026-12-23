<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Schema\ColumnType;

/**
 * What a procedure has given back in a parameter of it (docs/routines.md).
 *
 * @internal
 */
final readonly class Returned implements Expression, OfColumn
{
    /** @param string|null $text as the database has written it in its answer to CALL */
    public function __construct(public string $name, public ColumnType $type, public ?string $text = null)
    {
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
        return 'returned#' . $this->name;
    }
}
