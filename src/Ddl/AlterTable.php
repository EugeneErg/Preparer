<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Schema\Partitioning;
use EugeneErg\Preparer\Schema\Partition;
use EugeneErg\Preparer\Enum\RowSecurity;
use EugeneErg\Preparer\Range;
use EugeneErg\Preparer\Schema\IndexDrop;
use EugeneErg\Preparer\Schema\IndexChange;
use EugeneErg\Preparer\Schema\Index;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;

/**
 * ALTER TABLE: the columns as in new Table(), a new one as it is, another by what is done with it.
 *
 *     new AlterTable($users, [
 *         'phone' => Column::varchar(20)->nullable(),       // new
 *         'email' => Column::varchar(100)->change(),        // becomes exactly this
 *         'total' => Column::keep()->notNull()->default(5), // only this changes, the rest stays
 *         'name' => Column::rename('full_name'),
 *         'fax' => Column::drop(),
 *         'note' => Column::text()->after('email'),         // the place: MySQL's
 *     ], indexes: [
 *         'phone' => Index::on('phone'),                   // new: users_phone_idx
 *         'total' => Index::on('total')->unique()->change(), // another under the same name
 *         'name' => Index::rename('full_name'),
 *         'ix_old' => Index::drop()->exact(),
 *     ], comment: 'People who signed up');
 *
 * The partitions of a table that has them (docs/partitions.md): partitions: ['y2027' => Range::of(…), 'y2024' => Partition::drop()].
 *
 * Indexes read the columns as they are after the change, by their new names.
 */
final class AlterTable implements DdlStatement
{
    /** @var list<non-empty-list<mixed>> */
    private array $changes = [];

    /** What the database itself says of the table, for a dialect that writes a column anew (MySQL's SHOW CREATE TABLE). */
    private ?string $written = null;

    private ?Table $known = null;

    /** @var array<string, Index|IndexChange|IndexDrop> */
    private array $indexes = [];

    /**
     * @param array<string, Column<AbstractType>|ColumnChange|ColumnDrop> $columns
     * @param array<string, Index|IndexChange|IndexDrop> $indexes
     * @param array<string, Range|Partition|list<int|string|bool|\DateTimeInterface|null>> $partitions new ones, Partition::drop(), Partition::detach()
     * @param string|null $comment another comment of the table, '' — none; null — as it is
     * @param RowSecurity|null $rowSecurity whether its policies are asked (docs/policies.md)
     */
    public function __construct(public readonly Table $table, array $columns = [], array $indexes = [], public readonly ?string $comment = null, public readonly array $partitions = [], public readonly ?RowSecurity $rowSecurity = null)
    {
        foreach ($partitions as $name => $partition) {
            Partitioning::check(null, (string) $name, $partition);
        }

        $this->indexes = $indexes;

        foreach ($columns as $name => $column) {
            $this->column((string) $name, $column);
        }
    }

    /**
     * One more of $columns; the string syntax names a column as often as it likes.
     *
     * @internal
     * @param Column<AbstractType>|ColumnChange|ColumnDrop $column
     */
    public function column(string $name, Column|ColumnChange|ColumnDrop $column): self
    {
        if ($column instanceof Column) {
            $this->changes[] = ['addColumn', $name, $column->placed(), $column->change()];
        } elseif ($column instanceof ColumnDrop) {
            $this->changes[] = ['dropColumn', $name];
        } elseif ($column->column !== null) {
            $this->changes[] = ['alterColumn', $name, $column->column, $column];
        } elseif ($column->changes()) {
            $this->changes[] = ['changeColumn', $name, $column];
        }

        if ($column instanceof ColumnChange && $column->newName !== null) {
            $this->changes[] = ['renameColumn', $name, $column->newName];
        }

        // last, over what the column has become
        if ($column instanceof ColumnChange && ($column->dropsCheck || ($rule = $column->check ?? $column->column?->check) !== null)) {
            $this->changes[] = ['columnCheck', $name, $column->newName ?? $name, $column->dropsCheck ? null : $rule, $column->column];
        }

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

    /**
     * @internal for the string syntax
     */
    public function index(string $name, Index|IndexChange|IndexDrop $index): self
    {
        $this->indexes[$name] = isset($this->indexes[$name]) ? throw new \InvalidArgumentException(sprintf('The index "%s" is given twice.', $name)) : $index;

        return $this;
    }

    /**
     * @internal
     * @return array<string, Index|IndexChange|IndexDrop>
     */
    public function getIndexes(): array
    {
        return $this->indexes;
    }

    /** @internal the table with its columns as they are after the change, for its indexes; one not described stays so */
    public function changed(): Table
    {
        $columns = $this->table->getColumns();

        if ($columns === []) {
            return $this->table;
        }

        foreach ($this->changes as $change) {
            $name = (string) (is_scalar($change[1]) ? $change[1] : '');

            if ($change[0] === 'dropColumn') {
                unset($columns[$name]);
            } elseif ($change[0] === 'renameColumn' && isset($columns[$name]) && is_string($change[2])) {
                $columns[$change[2]] = $columns[$name];
                unset($columns[$name]);
            } elseif (($change[2] ?? null) instanceof Column) {
                $columns[$name] = $change[2];
            } elseif (($change[2] ?? null) instanceof ColumnChange && isset($columns[$name])) {
                $columns[$name] = $change[2]->applied($columns[$name]);
            }
        }

        return new Table($this->table->getName(), $this->table->getSchema(), $columns);
    }

    /** @internal */
    public function written(string $createTable): self
    {
        $alter = clone $this;
        $alter->written = $createTable;

        return $alter;
    }

    /** @internal with the table as the database has it, for a dialect that has to know the types of its columns */
    public function known(Table $table): self
    {
        $alter = clone $this;
        $alter->known = $table;

        return $alter;
    }

    /** @internal */
    public function getKnown(): Table
    {
        return $this->known ?? $this->table;
    }

    /**
     * @internal constraints dropped by their names, as what they are
     * @param array<string, Constraint> $constraints
     */
    public function resolved(array $constraints): self
    {
        $alter = clone $this;
        $alter->changes = array_map(
            static fn (array $c): array => $c[0] === 'dropConstraint' && is_string($c[1] ?? null) && isset($constraints[$c[1]]) ? ['dropConstraint', $constraints[$c[1]]] : $c,
            $this->changes,
        );

        return $alter;
    }

    /** @internal */
    public function getWritten(): ?string
    {
        return $this->written;
    }

    /**
     * @internal
     * @return list<string> columns whose old values are turned into new ones by an expression
     */
    public function getConverted(): array
    {
        $names = [];

        foreach ($this->changes as $change) {
            $said = $change[0] === 'alterColumn' ? $change[3] ?? null : $change[2] ?? null;
            $names = $said instanceof ColumnChange && $said->using !== null && is_string($change[1] ?? null) ? [...$names, $change[1]] : $names;
        }

        return $names;
    }

    /** @internal */
    public function hasColumnChecks(): bool
    {
        return in_array('columnCheck', array_column($this->changes, 0), true);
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
