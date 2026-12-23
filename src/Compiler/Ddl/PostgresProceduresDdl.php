<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use Closure;
use EugeneErg\Preparer\Schema\DbProcedure;

/** @internal */
final class PostgresProceduresDdl extends ProceduresDdl
{
    protected function overload(DbProcedure $procedure): string
    {
        $parameters = [];

        foreach ($procedure->parameters() as $name => $column) {
            $parameters[] = $procedure->mode($name) . ' ' . $this->columns->type($column->type);
        }

        return '(' . implode(', ', $parameters) . ')';
    }

    protected function routineWriter(Closure $expression, Closure $query, Closure $type): RoutineWriter
    {
        return new PostgresRoutine($this->text->spelling, $expression, $query, $type);
    }

    protected function written(string $name, string $rest, bool $orReplace): array
    {
        return ['CREATE ' . ($orReplace ? 'OR REPLACE ' : '') . "PROCEDURE $name $rest"];
    }
}
