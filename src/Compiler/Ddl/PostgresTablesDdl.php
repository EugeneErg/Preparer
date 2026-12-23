<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

/** @internal */
final class PostgresTablesDdl extends TablesDdl
{
    protected function like(string $table): string
    {
        return '(LIKE ' . $table . ' INCLUDING ALL)';
    }

    protected function renameTo(string $name, ?string $schema): string
    {
        return $this->text->quote($name);
    }
}
