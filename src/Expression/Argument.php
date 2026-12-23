<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Schema\ColumnType;

/**
 * A parameter of a function inside its body (docs/routines.md).
 *
 * @internal
 */
final readonly class Argument implements Expression, OfColumn
{
    /** @param non-empty-list<string> $path its name, of the function where columns are read beside it */
    public function __construct(public array $path, public ColumnType $type)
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
        return 'argument#' . implode('.', $this->path);
    }
}
