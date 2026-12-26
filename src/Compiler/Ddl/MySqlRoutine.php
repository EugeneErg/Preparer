<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Compiler\Dialect\MySqlMessages;
use EugeneErg\Preparer\Expression\Argument;
use EugeneErg\Preparer\Routine\RowsLoop;

/**
 * The stored programs of MySQL: SQL/PSM without FOR, its rows are read by a cursor.
 *
 * @internal
 */
final class MySqlRoutine extends RoutineWriter
{
    public function body(array $variables, array $steps): string
    {
        return 'BEGIN ' . implode('', array_map(fn (Argument $v): string => 'DECLARE ' . $this->declared($v) . ' ', $variables)) . $this->steps($steps) . ' END';
    }

    protected function nothing(): string
    {
        return 'BEGIN END;';
    }

    protected function assign(string $variable, string $value): string
    {
        return "SET $variable = $value;";
    }

    protected function while(string $label, string $condition, string $steps): string
    {
        return "$label: WHILE $condition DO $steps END WHILE $label;";
    }

    protected function rows(RowsLoop $loop, string $steps): string
    {
        [$label, $cursor, $done] = array_map($this->spelling->quote(...), [$loop->label, $loop->label . '_rows', $loop->label . '_done']);
        $row = implode(', ', array_map(fn (Argument $v): string => $this->name($v), $loop->row));

        // the end of the rows is told by a handler, that a query of the steps finding nothing calls, too: FALSE before each FETCH
        return "BEGIN DECLARE $done BOOLEAN DEFAULT FALSE; DECLARE $cursor CURSOR FOR " . ($this->query)($loop->query) . '; '
            . "DECLARE CONTINUE HANDLER FOR NOT FOUND SET $done = TRUE; OPEN $cursor; "
            . "$label: LOOP SET $done = FALSE; FETCH $cursor INTO $row; IF $done THEN LEAVE $label; END IF; $steps END LOOP $label; CLOSE $cursor; END;";
    }

    protected function leave(string $label, bool $next): string
    {
        return ($next ? 'ITERATE ' : 'LEAVE ') . $label . ';';
    }

    protected function notify(string $channel, string $message): never
    {
        throw MySqlMessages::none();
    }

    /** SIGNAL takes a variable, not an expression, and 128 characters. */
    protected function fail(string $message): string
    {
        return "BEGIN DECLARE `preparer_message` TEXT DEFAULT LEFT($message, 128); SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = `preparer_message`; END;";
    }
}
