<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Source\Table;

/**
 * A column of a changed row as it was before: OLD.total in RETURNING (docs/returning.md).
 *
 * @internal
 */
final readonly class Old implements Expression, OfColumn
{
    public function __construct(public Table $table, public string $column, public ColumnType $type)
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
        return 'old#' . spl_object_id($this->table) . '.' . $this->column;
    }
}
