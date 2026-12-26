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
        $dropped = $trigger->orReplace ? $this->drop(new DropTrigger($trigger->name, $trigger->table, ifExists: true)) : [];

        if (!$trigger->forStatement) {
            return [...$dropped, ...$this->ofRow($trigger)];
        }

        if ($trigger->before !== [] || $trigger->of !== []) {
            return [...$dropped, ...$this->ofStatement($trigger, $trigger->name, $trigger->changes())]; // reads no rows
        }

        // the rows are given to a trigger of one change only
        return [...$dropped, ...array_merge(...array_map(
            fn (int $i, Change $c): array => $this->ofStatement($trigger, $trigger->name . ($i === 0 ? '' : self::another($c)), [$c]),
            array_keys($trigger->changes()),
            $trigger->changes(),
        ))];
    }

    private static function another(Change $change): string
    {
        return '_statement_' . strtolower($change->value);
    }

    /** @return list<string> those a trigger of a statement may have beside its own name */
    private static function others(DropTrigger $trigger): array
    {
        return array_values(array_filter(
            array_map(static fn (Change $c): string => $trigger->name . self::another($c), [Change::Update, Change::Delete]),
            static fn (string $name): bool => strlen($trigger->table->getName() . '_' . $name . '_trigger') <= 63, // a longer one is not made
        ));
    }

    /**
     * @param non-empty-list<Change> $changes
     * @return non-empty-list<string>
     */
    private function ofStatement(CreateTrigger $trigger, string $name, array $changes): array
    {
        [$new, $old] = [$trigger->rows(true, $changes), $trigger->rows(false, $changes)];
        $body = $this->written($trigger, $new, $old, new Argument(['tg_op'], ColumnType::text()));
        $steps = $trigger->when === null ? $body->steps() : [new Branch(($trigger->when)($new, $old)->expression, $body->steps(), [])];
        $text = $this->routine()->trigger($body->variables(), $steps, 'RETURN NULL;');
        $given = [];

        foreach (['NEW' => $new, 'OLD' => $old] as $word => $rows) {
            $quoted = $this->text->quote($rows->getName());

            // kept by the database for the trigger, so only when it reads them
            if (str_contains($text, $quoted)) {
                $given[] = $word . ' TABLE AS ' . $quoted;
            }
        }

        return $this->both($trigger, $name, $changes, $text, ($given === [] ? '' : ' REFERENCING ' . implode(' ', $given)) . ' FOR EACH STATEMENT');
    }

    /** @return non-empty-list<string> */
    private function ofRow(CreateTrigger $trigger): array
    {
        $changes = $trigger->changes();
        $new = self::row($trigger, 'new', Change::Delete, $changes);
        $old = self::row($trigger, 'old', Change::Insert, $changes);
        $body = $this->written($trigger, $new, $old, new Argument(['tg_op'], ColumnType::text()));
        $when = $trigger->when === null ? null : ($trigger->when)($new, $old)->expression;
        // WHEN takes no query, and no old row where rows are inserted
        $outside = $when !== null && count($changes) === 1 && !FunctionBody::readsTables($when);
        $steps = $when === null || $outside ? $body->steps() : [new Branch($when, $body->steps(), [])];
        $text = $this->routine()->trigger($body->variables(), $steps, match (true) {
            $trigger->before === [] => 'RETURN NULL;',
            $changes === [Change::Delete] => 'RETURN OLD;',
            in_array(Change::Delete, $changes, true) => "IF TG_OP = 'DELETE' THEN RETURN OLD; END IF; RETURN NEW;",
            default => 'RETURN NEW;',
        });

        return $this->both($trigger, $trigger->name, $changes, $text, ' FOR EACH ROW' . ($outside ? ' WHEN (' . $this->text->expression($when) . ')' : ''));
    }

    private function routine(): PostgresRoutine
    {
        return new PostgresRoutine($this->text->spelling, $this->text->expression(...), $this->text->select(...), $this->columns->parameter(...));
    }

    /**
     * The function and the trigger that calls it.
     *
     * @param non-empty-list<Change> $changes
     * @return non-empty-list<string>
     */
    private function both(CreateTrigger $trigger, string $name, array $changes, string $text, string $each): array
    {
        $function = $this->function($trigger->table, $name);

        return [
            "DROP FUNCTION IF EXISTS $function()",
            "CREATE FUNCTION $function() RETURNS trigger $text",
            'CREATE TRIGGER ' . $this->text->quote(self::nameOf($trigger->table, $name, '')) . ($trigger->before === [] ? ' AFTER ' : ' BEFORE ')
                . implode(' OR ', array_map(fn (Change $c): string => $c->value . ($c === Change::Update && $trigger->of !== [] ? ' OF ' . $this->text->names($trigger->of) : ''), $changes))
                . ' ON ' . $this->text->name($trigger->table) . $each . " EXECUTE FUNCTION $function()",
        ];
    }

    public function drop(DropTrigger $trigger): array
    {
        $others = self::others($trigger);

        return [
            $this->dropped($trigger->table, $trigger->name, $trigger->ifExists),
            ...array_map(fn (string $name): string => $this->dropped($trigger->table, $name, true), $others),
            'DROP FUNCTION IF EXISTS ' . implode(', ', array_map(fn (string $name): string => $this->function($trigger->table, $name) . '()', [$trigger->name, ...$others])),
        ];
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
