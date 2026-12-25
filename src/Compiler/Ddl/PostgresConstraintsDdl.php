<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Schema\Constraint;

/** @internal */
final class PostgresConstraintsDdl extends ConstraintsDdl
{
    /** Of all versions; UNIQUE (… WITHOUT OVERLAPS) itself is of PostgreSQL 18. */
    protected function exclusion(Table $table, Constraint $constraint): string
    {
        return 'CONSTRAINT ' . $this->text->quote($constraint->nameIn($table->getName())) . ' EXCLUDE USING gist ('
            . implode(', ', [...array_map(fn (string $c): string => $this->text->quote($c) . ' WITH =', $constraint->columns), $this->text->quote((string) $constraint->withoutOverlaps) . ' WITH &&']) . ')'
            . ($constraint->check === null ? '' : ' WHERE (' . $this->text->expression($constraint->check, $table) . ')')
            . ($constraint->deferrable === null ? '' : ' ' . $constraint->deferrable->value);
    }

    public function dropCheck(string $name): string
    {
        return 'DROP CONSTRAINT IF EXISTS ' . $this->text->quote($name);
    }

    public function drop(Constraint|string $constraint, string $table): string
    {
        return 'DROP CONSTRAINT ' . $this->text->quote(is_string($constraint) ? $constraint : $constraint->nameIn($table));
    }
}
