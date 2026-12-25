<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;

/** @internal */
final class MySqlTablesDdl extends TablesDdl
{
    public function truncate(array $tables, bool $restartIdentity, bool $cascade): array
    {
        if (!$restartIdentity) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'MySQL always restarts AUTO_INCREMENT on TRUNCATE.');
        }

        if ($cascade) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'TRUNCATE … CASCADE.');
        }

        // one table each: MySQL's takes no list
        return array_map(static fn (string $t): string => 'TRUNCATE TABLE ' . $t, $tables);
    }

    protected function dropTemporary(bool $ifExists, array $tables): string
    {
        return 'DROP TEMPORARY TABLE ' . ($ifExists ? 'IF EXISTS ' : '') . implode(', ', array_map($this->text->name(...), $tables));
    }

    protected function withoutData(string $query): string
    {
        return 'SELECT * FROM (' . $query . ') AS `q` LIMIT 0';
    }

    protected function like(string $table): string
    {
        return 'LIKE ' . $table;
    }

    /** Qualified, or MySQL would move the table into the default database. */
    protected function renameTo(string $name, ?string $schema): string
    {
        return ($schema === null ? '' : $this->text->quote($schema) . '.') . $this->text->quote($name);
    }
}
