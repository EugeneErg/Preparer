<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Source\Table;

/**
 * DROP POLICY. The policies of the table are asked still: with none left no row is seen, until
 * new AlterTable($table, rowSecurity: RowSecurity::Off).
 */
final readonly class DropPolicy implements DdlStatement
{
    public function __construct(public string $name, public Table $table, public bool $ifExists = false)
    {
    }
}
