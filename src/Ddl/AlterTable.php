<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Source\Table;

/**
 * ALTER TABLE with any number of changes, done as one statement.
 *
 * alterColumn() takes the whole new definition: PostgreSQL gets ALTER COLUMN … TYPE / SET NOT NULL /
 * SET DEFAULT, MySQL MODIFY COLUMN — the same result.
 */
final class AlterTable implements DdlStatement
{
    /** @var list<non-empty-list<mixed>> */
    private array $changes = [];

    public function __construct(public readonly Table $table)
    {
    }

    public function addColumn(string $name, Column $column): self
    {
        $this->changes[] = ['addColumn', $name, $column];

        return $this;
    }

    public function dropColumn(string $name): self
    {
        $this->changes[] = ['dropColumn', $name];

        return $this;
    }

    public function renameColumn(string $from, string $to): self
    {
        $this->changes[] = ['renameColumn', $from, $to];

        return $this;
    }

    public function alterColumn(string $name, Column $column): self
    {
        $this->changes[] = ['alterColumn', $name, $column];

        return $this;
    }

    public function addConstraint(Constraint $constraint): self
    {
        $this->changes[] = ['addConstraint', $constraint];

        return $this;
    }

    /** By the constraint (its kind and name are known) or by name only (MySQL 8.0.19+). */
    public function dropConstraint(Constraint|string $constraint): self
    {
        $this->changes[] = ['dropConstraint', $constraint];

        return $this;
    }

    /** @return list<non-empty-list<mixed>> */
    public function getChanges(): array
    {
        return $this->changes;
    }
}
