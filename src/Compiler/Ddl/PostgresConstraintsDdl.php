<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Schema\Constraint;

/** @internal */
final class PostgresConstraintsDdl extends ConstraintsDdl
{
    public function drop(Constraint|string $constraint, string $table): string
    {
        return 'DROP CONSTRAINT ' . $this->text->quote(is_string($constraint) ? $constraint : $constraint->nameIn($table));
    }
}
