<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\DbFunction;

/** @internal */
final class PostgresFunctionsDdl extends FunctionsDdl
{
    protected function overload(DbFunction $function): string
    {
        return '(' . implode(', ', array_map(fn (Column $c): string => $this->columns->type($c->type), $function->parameters)) . ')';
    }

    protected function routineWriter(\Closure $expression, \Closure $query, \Closure $type): RoutineWriter
    {
        return new PostgresRoutine($this->text->spelling, $expression, $query, $type);
    }

    protected function traits(FunctionBody $body): string
    {
        return $body->random || $body->changes ? 'VOLATILE' : ($body->reads || $body->moments || $body->calls || $body->session ? 'STABLE' : 'IMMUTABLE');
    }

    protected function written(string $name, string $rest, bool $orReplace): array
    {
        return ['CREATE ' . ($orReplace ? 'OR REPLACE ' : '') . "FUNCTION $name $rest"];
    }

    protected function argumentPath(string $function, string $parameter, bool $among): array
    {
        return $among ? [$function, $parameter] : [$parameter];
    }
}
