<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

/** @internal */
final class MySqlFunctionsDdl extends FunctionsDdl
{
    protected function routineWriter(\Closure $expression, \Closure $query, \Closure $type): RoutineWriter
    {
        return new MySqlRoutine($this->text->spelling, $expression, $query, $type);
    }

    protected function traits(FunctionBody $body): string
    {
        return match (true) {
            $body->reads => 'READS SQL DATA',
            $body->random, $body->now => 'NOT DETERMINISTIC NO SQL',
            default => 'DETERMINISTIC',
        };
    }

    /** No OR REPLACE for functions: the old one dropped. */
    protected function written(string $name, string $rest, bool $orReplace): array
    {
        return [...($orReplace ? ["DROP FUNCTION IF EXISTS $name"] : []), "CREATE FUNCTION $name $rest"];
    }

    /** A parameter wins over a column of its name, and all our columns say their table. */
    protected function argumentPath(string $function, string $parameter, bool $among): array
    {
        return [$parameter];
    }
}
