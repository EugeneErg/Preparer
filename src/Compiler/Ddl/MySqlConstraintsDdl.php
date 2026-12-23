<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\ConstraintKind;

/** @internal */
final class MySqlConstraintsDdl extends ConstraintsDdl
{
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
            ConstraintKind::ForeignKey => 'DROP FOREIGN KEY ' . $name,
            ConstraintKind::Check => 'DROP CHECK ' . $name,
        };
    }
}
