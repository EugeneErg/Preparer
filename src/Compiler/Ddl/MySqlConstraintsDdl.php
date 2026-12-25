<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\ConstraintKind;

/** @internal */
final class MySqlConstraintsDdl extends ConstraintsDdl
{
    /** The index by which the trigger finds the rows to compare with. */
    protected function exclusion(Table $table, Constraint $constraint): string
    {
        if ($constraint->deferrable !== null) {
            $this->text->need(DdlFeature::Deferrable);
        }

        foreach ($constraint->columns as $column) {
            $definition = $table->getColumns()[$column] ?? null;

            if ($definition !== null) {
                $this->columns->checkKeyType($definition->type, $column);
            }
        }

        return $constraint->columns === [] ? '' : 'INDEX ' . $this->text->quote($constraint->nameIn($table->getName())) . ' (' . $this->text->names($constraint->columns) . ')';
    }

    public function around(Table $table, array $constraints, ?Table $known = null, bool $filled = false, bool $ifNotExists = false): array
    {
        [$before, $after] = [[], []];

        foreach ($constraints as $constraint) {
            if ($constraint->kind === ConstraintKind::Exclusion) {
                $made = new MySqlExclusion($this->text, $table, $known ?? $table, $constraint);
                $before = $made->before();
                array_push($after, ...$made->after($ifNotExists), ...($filled ? [$made->check()] : []));
            }
        }

        return [$before, $after];
    }

    public function beforeDrop(Constraint $constraint, Table $table): array
    {
        return $constraint->kind === ConstraintKind::Exclusion ? (new MySqlExclusion($this->text, $table, $table, $constraint))->drop() : [];
    }

    public function dropCheck(string $name): string
    {
        return 'DROP CHECK ' . $this->text->quote($name);
    }

    public function drop(Constraint|string $constraint, string $table): string
    {
        if (is_string($constraint)) {
            if (!$this->text->supports(DdlFeature::DropConstraintByName)) {
                throw new PlacementException(PlacementError::FeatureNotSupported, 'DROP CONSTRAINT by name before MySQL 8.0.19: give the constraint itself.');
            }

            return 'DROP CONSTRAINT ' . $this->text->quote($constraint);
        }

        $name = $this->text->quote($constraint->nameIn($table));

        return match ($constraint->kind) {
            ConstraintKind::PrimaryKey => 'DROP PRIMARY KEY',
            ConstraintKind::Unique => 'DROP INDEX ' . $name,
            ConstraintKind::Exclusion => $constraint->columns === [] ? '' : 'DROP INDEX ' . $name,
            ConstraintKind::ForeignKey => 'DROP FOREIGN KEY ' . $name,
            ConstraintKind::Check => 'DROP CHECK ' . $name,
        };
    }
}
