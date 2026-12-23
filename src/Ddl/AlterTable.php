<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use DateTimeInterface;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;

/**
 * ALTER TABLE with any number of changes, done as one statement.
 *
 * alterColumn() takes the whole new definition: PostgreSQL gets ALTER COLUMN … TYPE / SET NOT NULL /
 * SET DEFAULT, MySQL MODIFY COLUMN — the same result. setType(), setNotNull(), dropNotNull(), setDefault() and
 * dropDefault() change one thing and keep the rest, of a table that is not described too (docs/ddl.md).
 */
final class AlterTable implements DdlStatement
{
    /** @var list<non-empty-list<mixed>> */
    private array $changes = [];

    /** What the database itself says of the table, for a dialect that writes a column anew (MySQL's SHOW CREATE TABLE). */
    private ?string $written = null;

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

    /** ALTER COLUMN … SET DATA TYPE. */
    public function setType(string $name, ColumnType $type): self
    {
        return $this->change($name, new ColumnChange(type: $type));
    }

    public function setNotNull(string $name): self
    {
        return $this->change($name, new ColumnChange(nullable: false));
    }

    public function dropNotNull(string $name): self
    {
        return $this->change($name, new ColumnChange(nullable: true));
    }

    /** A literal, or an expression such as Sql::now(). */
    public function setDefault(string $name, AbstractType|int|float|string|bool|DateTimeInterface|null $value): self
    {
        return $this->change($name, new ColumnChange(default: $value instanceof AbstractType ? $value->expression : new Literal($value)));
    }

    public function dropDefault(string $name): self
    {
        return $this->change($name, new ColumnChange(dropsDefault: true));
    }

    private function change(string $name, ColumnChange $change): self
    {
        $this->changes[] = ['changeColumn', $name, $change];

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

    /** @internal the same changes of a table as the database has it */
    public function of(Table $table): self
    {
        $alter = new self($table);
        $alter->changes = $this->changes;

        return $alter;
    }

    /** @internal */
    public function written(string $createTable): self
    {
        $alter = clone $this;
        $alter->written = $createTable;

        return $alter;
    }

    /** @internal */
    public function getWritten(): ?string
    {
        return $this->written;
    }

    /**
     * @internal
     * @return list<ColumnChange> what is changed in columns by one thing
     */
    public function getColumnChanges(): array
    {
        return array_values(array_filter(array_map(static fn (array $c): mixed => $c[2] ?? null, $this->changes), static fn (mixed $c): bool => $c instanceof ColumnChange));
    }

    /** @return list<non-empty-list<mixed>> */
    public function getChanges(): array
    {
        return $this->changes;
    }
}
