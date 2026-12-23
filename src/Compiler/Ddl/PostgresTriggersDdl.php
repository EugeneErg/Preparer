<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Ddl\CreateTrigger;
use EugeneErg\Preparer\Ddl\DropTrigger;
use EugeneErg\Preparer\Enum\Change;
use EugeneErg\Preparer\Expression\Argument;
use EugeneErg\Preparer\Routine\Branch;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Source\Table;

/**
 * A trigger of PostgreSQL calls a function: both are made and dropped together.
 *
 * @internal
 */
final class PostgresTriggersDdl extends TriggersDdl
{
    /** The function is dropped first, though there is none: one left by a table dropped. One of use to another trigger is not dropped, that is an error. */
    public function create(CreateTrigger $trigger): array
    {
        $changes = $trigger->changes();
        $new = self::row($trigger, 'new', Change::Delete, $changes);
        $old = self::row($trigger, 'old', Change::Insert, $changes);
        $body = $this->written($trigger, $new, $old, new Argument(['tg_op'], ColumnType::text()));
        $when = $trigger->when === null ? null : ($trigger->when)($new, $old)->expression;
        // WHEN takes no query, and no old row where rows are inserted
        $outside = $when !== null && count($changes) === 1 && !FunctionBody::readsTables($when);
        $steps = $when === null || $outside ? $body->steps() : [new Branch($when, $body->steps(), [])];
        $function = $this->function($trigger->table, $trigger->name);
        $table = $this->text->name($trigger->table);
        $routine = new PostgresRoutine($this->text->spelling, $this->text->expression(...), $this->text->select(...), $this->columns->parameter(...));

        return [
            ...($trigger->orReplace ? [$this->dropped($trigger->table, $trigger->name, true)] : []),
            "DROP FUNCTION IF EXISTS $function()",
            "CREATE FUNCTION $function() RETURNS trigger " . $routine->trigger($body->variables(), $steps, match (true) {
                $trigger->before === [] => 'RETURN NULL;',
                $changes === [Change::Delete] => 'RETURN OLD;',
                in_array(Change::Delete, $changes, true) => "IF TG_OP = 'DELETE' THEN RETURN OLD; END IF; RETURN NEW;",
                default => 'RETURN NEW;',
            }),
            'CREATE TRIGGER ' . $this->text->quote(self::nameOf($trigger->table, $trigger->name, '')) . ($trigger->before === [] ? ' AFTER ' : ' BEFORE ')
                . implode(' OR ', array_map(fn (Change $c): string => $c->value . ($c === Change::Update && $trigger->of !== [] ? ' OF ' . $this->text->names($trigger->of) : ''), $changes))
                . " ON $table FOR EACH ROW" . ($outside ? ' WHEN (' . $this->text->expression($when) . ')' : '') . " EXECUTE FUNCTION $function()",
        ];
    }

    public function drop(DropTrigger $trigger): array
    {
        return [$this->dropped($trigger->table, $trigger->name, $trigger->ifExists), 'DROP FUNCTION IF EXISTS ' . $this->function($trigger->table, $trigger->name) . '()'];
    }

    private function dropped(Table $table, string $name, bool $ifExists): string
    {
        return 'DROP TRIGGER ' . ($ifExists ? 'IF EXISTS ' : '') . $this->text->quote(self::nameOf($table, $name, '')) . ' ON ' . $this->text->name($table);
    }

    private function function(Table $table, string $name): string
    {
        return $this->text->qualified($table->getSchema(), self::nameOf($table, $name, '_trigger'));
    }
}
