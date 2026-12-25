<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\ConstraintKind;
use EugeneErg\Preparer\Schema\ReferenceAction;
use EugeneErg\Preparer\Source\Table;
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

        foreach ($table->getColumns() as $name => $column) {
            if ($column->primaryKey) {
                $primary[] = $name;
            }

            if ($column->unique) {
                $result[] = Constraint::unique([$name], nullsEqual: $column->nullsEqual);
            }

            if ($column->references !== null) {
                $result[] = Constraint::foreignKey([$name], [$column->references], $column->onDelete, $column->onUpdate);
            }
        }

        return array_merge($primary === [] ? [] : [Constraint::primaryKey($primary)], $result, $table->getConstraints());
    }

    public function write(Table $table, Constraint $constraint): string
    {
        $sql = 'CONSTRAINT ' . $this->text->quote($constraint->nameIn($table->getName())) . ' ';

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
        };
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

    /** The clause of ALTER TABLE that drops it. */
    abstract public function drop(Constraint|string $constraint, string $table): string;
}
