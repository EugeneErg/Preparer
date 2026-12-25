<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Ddl\SetConstraints;
use EugeneErg\Preparer\Enum\Deferrable;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\ConstraintKind;
use EugeneErg\Preparer\Schema\ReferenceAction;
use EugeneErg\Preparer\Source\Table;
use InvalidArgumentException;
use LogicException;

/**
 * Keys, references and checks of a table.
 *
 * @internal
 */
abstract class ConstraintsDdl
{
    public function __construct(protected readonly DdlText $text, protected readonly ColumnsDdl $columns)
    {
    }

    /**
     * The table's constraints, with the ones written on columns (primaryKey(), unique(), references()).
     *
     * @return list<Constraint>
     */
    public function all(Table $table): array
    {
        $primary = [];
        $result = [];
        $later = null;

        foreach ($table->getColumns() as $name => $column) {
            if ($column->primaryKey) {
                $primary[] = $name;
                $later ??= $column->deferrable;
            }

            if ($column->unique) {
                $result[] = self::later(Constraint::unique([$name], nullsEqual: $column->nullsEqual), $column->deferrable);
            }

            if ($column->references !== null) {
                $result[] = self::later(Constraint::foreignKey([$name], [$column->references], $column->onDelete, $column->onUpdate), $column->deferrable);
            }

            if ($column->check !== null) {
                $result[] = self::ofColumn($table, (string) $name, $column->check, $table->__get((string) $name));
            }
        }

        return array_merge($primary === [] ? [] : [self::later(Constraint::primaryKey($primary), $later)], $result, $table->getConstraints());
    }

    /**
     * The rule of a column, named by it.
     *
     * @param \Closure(AbstractType): mixed $rule
     */
    private static function ofColumn(Table $table, string $name, \Closure $rule, AbstractType $value): Constraint
    {
        $condition = $rule($value);

        return $condition instanceof BooleanType
            ? Constraint::check($condition, self::checkName($table, $name))
            : throw new InvalidArgumentException(sprintf('check() of "%s" gives a condition: fn ($v) => $v->greater(0).', $name));
    }

    public static function checkName(Table $table, string $column): string
    {
        return $table->getName() . '_' . $column . '_check';
    }

    /**
     * "ADD CONSTRAINT … CHECK (…)" of a column added or changed.
     *
     * @param Column<AbstractType>|null $column as it becomes; null — not known besides the table's description
     * @param \Closure(AbstractType): mixed $rule
     */
    public function addCheck(Table $table, string $name, ?Column $column, \Closure $rule): string
    {
        $columns = $table->getColumns();

        if ($columns !== [] && $column !== null) {
            $table = new Table($table->getName(), $table->getSchema(), [...$columns, $name => $column]);
        }

        $value = $columns === [] && $column !== null ? $table->column($name, $column) : $table->__get($name);

        return 'ADD ' . $this->write($table, self::ofColumn($table, $name, $rule, $value));
    }

    /** "DROP CONSTRAINT …" of the rule of a column; IF EXISTS where the database has it. */
    abstract public function dropCheck(string $name): string;

    private static function later(Constraint $constraint, ?Deferrable $deferrable): Constraint
    {
        return $deferrable === null ? $constraint : $constraint->deferrable($deferrable === Deferrable::Immediate);
    }

    /** SET CONSTRAINTS … */
    public function set(SetConstraints $statement): string
    {
        return $this->text->need(DdlFeature::Deferrable) . 'SET CONSTRAINTS '
            . ($statement->names === [] ? 'ALL' : implode(', ', array_map(fn (string $n): string => $this->text->qualified($statement->schema, $n), $statement->names)))
            . ($statement->deferred ? ' DEFERRED' : ' IMMEDIATE');
    }

    public function write(Table $table, Constraint $constraint): string
    {
        $sql = 'CONSTRAINT ' . $this->text->quote($constraint->nameIn($table->getName())) . ' ';

        if ($constraint->kind === ConstraintKind::Exclusion) {
            return $this->exclusion($table, $constraint);
        }

        if ($constraint->kind !== ConstraintKind::Check) {
            foreach ($constraint->columns as $column) {
                $definition = $table->getColumns()[$column] ?? null;

                if ($definition !== null) {
                    $this->columns->checkKeyType($definition->type, $column);
                }
            }
        }

        return $sql . match ($constraint->kind) {
            ConstraintKind::PrimaryKey => 'PRIMARY KEY (' . $this->text->names($constraint->columns) . ')',
            ConstraintKind::Unique => 'UNIQUE ' . ($constraint->nullsEqual ? $this->text->need(DdlFeature::NullsEqual) . 'NULLS NOT DISTINCT ' : '') . '(' . $this->text->names($constraint->columns) . ')',
            ConstraintKind::ForeignKey => $this->foreignKey($constraint),
            ConstraintKind::Check => $this->text->need(DdlFeature::CheckConstraints)
                . 'CHECK (' . $this->text->expression($constraint->check ?? throw new LogicException('No condition.'), $table) . ')',
        } . ($constraint->deferrable === null ? '' : $this->text->need(DdlFeature::Deferrable) . ' ' . $constraint->deferrable->value);
    }

    private function foreignKey(Constraint $constraint): string
    {
        $sql = 'FOREIGN KEY (' . $this->text->names($constraint->columns) . ') REFERENCES '
            . ($constraint->referencedSchema === null ? '' : $this->text->quote($constraint->referencedSchema) . '.')
            . $this->text->quote((string) $constraint->referencedTable)
            . ' (' . $this->text->names(array_map(static fn (Field $f): string => $f->name, $constraint->references)) . ')';

        foreach (['DELETE' => $constraint->onDelete, 'UPDATE' => $constraint->onUpdate] as $event => $action) {
            if ($action === ReferenceAction::SetDefault) {
                $this->text->need(DdlFeature::SetDefaultAction);
            }

            if ($action !== ReferenceAction::NoAction) {
                $sql .= ' ON ' . $event . ' ' . $action->value;
            }
        }

        return $sql;
    }

    /** The clause of ranges that may not overlap; '' — none is needed. */
    abstract protected function exclusion(Table $table, Constraint $constraint): string;

    /**
     * Statements around the one that makes a table or adds constraints to it.
     *
     * @param list<Constraint> $constraints
     * @param Table|null $known the table as the database has it, when $table does not say the types
     * @param bool $filled the table is there already and may have rows
     * @return array{list<string>, list<string>} before it, after it
     */
    public function around(Table $table, array $constraints, ?Table $known = null, bool $filled = false, bool $ifNotExists = false): array
    {
        return [[], []];
    }

    /** @return list<string> statements before the one that drops it */
    public function beforeDrop(Constraint $constraint, Table $table): array
    {
        return [];
    }

    /** The clause of ALTER TABLE that drops it; '' — none is needed. */
    abstract public function drop(Constraint|string $constraint, string $table): string;
}
