<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use Closure;

/** @internal */
final class MySqlProceduresDdl extends ProceduresDdl
{
    protected function routineWriter(Closure $expression, Closure $query, Closure $type): RoutineWriter
    {
        return new MySqlRoutine($this->text->spelling, $expression, $query, $type);
    }

    /** No OR REPLACE: the old one dropped. */
    protected function written(string $name, string $rest, bool $orReplace): array
    {
        return [...($orReplace ? ["DROP PROCEDURE IF EXISTS $name"] : []), "CREATE PROCEDURE $name $rest"];
    }
}
