<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Source\Table;

/**
 * In an upsert's update: the value the conflicting row would have been inserted with
 * (EXCLUDED.col in PostgreSQL, the row alias in MySQL).
 */
final readonly class Excluded implements Expression
{
    public function __construct(public Table $table, public string $column, public SqlType $type)
    {
    }

    public function sqlType(): SqlType
    {
        return $this->type;
    }

    public function identity(): string
    {
        return 'excluded#' . spl_object_id($this->table) . '.' . $this->column;
    }
}
