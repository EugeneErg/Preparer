<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Source\Table;

/** @internal */
final class PostgresTablesDdl extends TablesDdl
{
    /** In the schema of the connection's temporary ones. */
    protected function dropTemporary(bool $ifExists, array $tables): string
    {
        return 'DROP TABLE ' . ($ifExists ? 'IF EXISTS ' : '') . implode(', ', array_map(fn (Table $t): string => $this->text->qualified(PostgresColumnsDdl::TEMPORARY, $t->getName()), $tables));
    }

    protected function like(string $table): string
    {
        return '(LIKE ' . $table . ' INCLUDING ALL)';
    }

    protected function renameTo(string $name, ?string $schema): string
    {
        return $this->text->quote($name);
    }
}
