<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Schema\ConstraintKind;
use EugeneErg\Preparer\Ddl\AnalyzeTable;
use EugeneErg\Preparer\Ddl\RenameTable;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;

/** @internal */
final class MySqlTablesDdl extends TablesDdl
{
    /** Ranges that may not overlap are kept by triggers, and those say the table's name: the constraint keeps its own. */
    protected function renamed(RenameTable $statement): array
    {
        $table = $statement->known ?? $statement->table;
        $renamed = new Table($statement->newName, $table->getSchema(), $table->getColumns());
        $made = [];

        foreach ($table->getConstraints() as $constraint) {
            if ($constraint->kind === ConstraintKind::Exclusion) {
                $exclusion = new MySqlExclusion($this->text, $table, $table, $constraint);
                array_push($made, ...$exclusion->drop(), ...$exclusion->on($renamed));
            }
        }

        return $made;
    }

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

    public function analyze(AnalyzeTable $statement): array
    {
        return $statement->columns === []
            ? ['ANALYZE TABLE ' . implode(', ', array_map($this->text->name(...), $statement->tables))]
            : throw new PlacementException(PlacementError::FeatureNotSupported, 'ANALYZE of some columns: MySQL looks at the whole table (docs/explain.md).');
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
