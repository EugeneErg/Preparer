<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Expression\Argument;
use EugeneErg\Preparer\Routine\RowsLoop;
use EugeneErg\Preparer\Routine\Step;

/**
 * PL/pgSQL.
 *
 * @internal
 */
final class PostgresRoutine extends RoutineWriter
{
    public function body(array $variables, array $steps): string
    {
        return $this->text($variables, $this->steps($steps));
    }

    /**
     * Of a trigger: its function gives the row back.
     *
     * @param list<Argument> $variables
     * @param list<Step> $steps
     */
    public function trigger(array $variables, array $steps, string $return): string
    {
        return $this->text($variables, $this->steps($steps) . ' ' . $return);
    }

    /** @param list<Argument> $variables */
    private function text(array $variables, string $steps): string
    {
        $declared = implode(' ', array_map($this->declared(...), $variables));
        // columns say their table here, so a bare name is a variable, as in MySQL
        $body = "\n#variable_conflict use_variable\n" . ($declared === '' ? '' : 'DECLARE ' . $declared . ' ') . 'BEGIN ' . $steps . ' END ';

        for ($tag = '$body$', $i = 1; str_contains($body, $tag); ++$i) {
            $tag = '$body' . $i . '$';
        }

        return 'LANGUAGE plpgsql AS ' . $tag . $body . $tag;
    }

    protected function nothing(): string
    {
        return 'NULL;';
    }

    protected function assign(string $variable, string $value): string
    {
        return $variable . ' := ' . $value . ';';
    }

    protected function while(string $label, string $condition, string $steps): string
    {
        return "<<$label>> WHILE $condition LOOP $steps END LOOP;";
    }

    protected function rows(RowsLoop $loop, string $steps): string
    {
        return '<<' . $this->spelling->quote($loop->label) . '>> FOR ' . implode(', ', array_map(fn (Argument $v): string => $this->name($v), $loop->row))
            . ' IN ' . ($this->query)($loop->query) . ' LOOP ' . ($steps === '' ? $this->nothing() : $steps) . ' END LOOP;';
    }

    protected function leave(string $label, bool $next): string
    {
        return ($next ? 'CONTINUE ' : 'EXIT ') . $label . ';';
    }

    protected function notify(string $channel, string $message): string
    {
        return 'PERFORM pg_notify(' . $this->spelling->literal($channel) . ", CAST($message AS text));";
    }

    protected function fail(string $message): string
    {
        return 'RAISE EXCEPTION USING MESSAGE = ' . $message . ';';
    }
}
