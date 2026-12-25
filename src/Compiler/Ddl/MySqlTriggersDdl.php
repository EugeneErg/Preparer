<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Ddl\CreateTrigger;
use EugeneErg\Preparer\Ddl\DropTrigger;
use EugeneErg\Preparer\Enum\Change;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Routine\Branch;
use EugeneErg\Preparer\Routine\TriggerBody;
use EugeneErg\Preparer\Source\Table;

/**
 * A trigger of MySQL is of one change: several are made for several.
 *
 * @internal
 */
final class MySqlTriggersDdl extends TriggersDdl
{
    public function create(CreateTrigger $trigger): array
    {
        if ($trigger->forStatement) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'forStatement: MySQL has triggers of a row only, and none of them knows that it is the last. A sum is kept row by row: add $new->total, take away $old->total (docs/triggers.md).');
        }

        if ($trigger->of !== []) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'UPDATE OF: MySQL does not tell which columns are set. Ask whether the value is another: when: fn ($new, $old) => $new->total->same($old->total)->not() (docs/triggers.md).');
        }

        return [
            ...($trigger->orReplace ? $this->drop(new DropTrigger($trigger->name, $trigger->table, ifExists: true)) : []),
            ...array_map(fn (Change $change): string => $this->of($trigger, $change), $trigger->changes()),
        ];
    }

    public function drop(DropTrigger $trigger): array
    {
        return array_map(fn (string $name): string => 'DROP TRIGGER IF EXISTS ' . $this->text->qualified($trigger->table->getSchema(), $name), self::names($trigger->table, $trigger->name));
    }

    /** @return non-empty-list<string> all that may have been made for it */
    public static function names(Table $table, string $name): array
    {
        return array_map(static fn (Change $c): string => self::nameOf($table, $name, '_' . strtolower($c->value)), Change::cases());
    }

    private function of(CreateTrigger $trigger, Change $change): string
    {
        $new = self::row($trigger, 'NEW', Change::Delete, [$change]);
        $old = self::row($trigger, 'OLD', Change::Insert, [$change]);
        $body = $this->written($trigger, $new, $old, new Literal($change->value));
        $when = $trigger->when === null ? null : ($trigger->when)($new, $old)->expression;
        $this->check($trigger, $body, $when === null ? [] : $this->text->tables($when));
        $routine = new MySqlRoutine($this->text->spelling, $this->text->expression(...), $this->text->select(...), $this->columns->parameter(...));

        return 'CREATE TRIGGER ' . $this->text->qualified($trigger->table->getSchema(), self::nameOf($trigger->table, $trigger->name, '_' . strtolower($change->value)))
            . ($trigger->before === [] ? ' AFTER ' : ' BEFORE ') . $change->value . ' ON ' . $this->text->name($trigger->table) . ' FOR EACH ROW '
            . $routine->body($body->variables(), $when === null ? $body->steps() : [new Branch($when, $body->steps(), [])]);
    }

    /**
     * Its own table: MySQL lets it not be changed, and gives it half-changed, row by row, where PostgreSQL gives it as
     * the whole statement has left it.
     *
     * @param list<Table> $read
     */
    private function check(CreateTrigger $trigger, TriggerBody $body, array $read): void
    {
        $own = static fn (Table $t): bool => $t->getName() === $trigger->table->getName() && $t->getSchema() === $trigger->table->getSchema();

        foreach ($body->changes() as $change) {
            if ($own($change instanceof InsertQuery ? $change->into : $change->target)) {
                throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('A trigger of "%s" that changes "%1$s": MySQL refuses it at each change. The row itself is changed before it is written: before: […], $b->set($new->total, …) (docs/triggers.md).', $trigger->table->getName()));
            }
        }

        if ($trigger->after !== [] && array_filter([...$read, ...array_merge([], ...array_map($this->text->tables(...), [...$body->expressions(), ...$body->queries(), ...$body->changes()]))], $own) !== []) {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('A trigger after a change of "%s" that reads "%1$s": in MySQL it sees the rows changed so far, in PostgreSQL all of them (docs/triggers.md).', $trigger->table->getName()));
        }
    }
}
