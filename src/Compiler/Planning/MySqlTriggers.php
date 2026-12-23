<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Planning;

use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Ddl\MySqlTriggersDdl;
use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Ddl\CreateTrigger;
use EugeneErg\Preparer\Ddl\DropTrigger;
use EugeneErg\Preparer\Plan\Answer;
use EugeneErg\Preparer\Plan\Result;
use EugeneErg\Preparer\Source\Table;
use Generator;
use LogicException;
use Throwable;

/**
 * Triggers of MySQL (docs/triggers.md): several for one of ours, in no transaction, and with no OR REPLACE.
 *
 * @internal
 */
final readonly class MySqlTriggers
{
    public function __construct(private MySqlCompiler $mysql)
    {
    }

    /** @return Generator<int, CompiledQuery, Answer, Result> */
    public function created(CreateTrigger $trigger): Generator
    {
        yield from $this->make($trigger);

        return new Result([], 0);
    }

    /**
     * The new one is tried on an empty table of the same columns: with a mistake in it, the old one stays. Then the table
     * is locked, so that no change of another connection passes between the two.
     *
     * @return Generator<int, CompiledQuery, Answer, Result>
     */
    public function replaced(CreateTrigger $trigger): Generator
    {
        $replacing = $this->mysql->compile($trigger);
        $of = $trigger->table;
        $trial = new Table(mb_strcut($of->getName(), 0, 63 - strlen('_' . $trigger->name . '_update_try')) . '_try', $of->getSchema(), $of->getColumns());
        $name = $this->mysql->schema()->name(...);
        $drop = new CompiledQuery('DROP TABLE IF EXISTS ' . $name($trial->getName(), $trial->getSchema()));

        yield $drop; // of a try cut short
        yield new CompiledQuery('CREATE TABLE ' . $name($trial->getName(), $trial->getSchema()) . ' LIKE ' . $name($of->getName(), $of->getSchema()));

        try {
            yield from $this->make($trigger->on($trial));
        } catch (Throwable $e) {
            yield from StandardPlanner::quietly($drop);

            throw $e;
        }

        yield $drop;
        $unlock = new CompiledQuery('UNLOCK TABLES');

        try {
            yield new CompiledQuery('LOCK TABLES ' . $name($of->getName(), $of->getSchema()) . ' WRITE');
            yield $replacing;
        } catch (Throwable $e) {
            yield from StandardPlanner::quietly($unlock);

            throw $e;
        }

        yield $unlock;

        return new Result([], 0);
    }

    /** @return Generator<int, CompiledQuery, Answer, Result> */
    public function dropped(DropTrigger $trigger): Generator
    {
        if (!$trigger->ifExists) {
            $names = MySqlTriggersDdl::names($trigger->table, $trigger->name);
            $answer = yield new CompiledQuery(
                'SELECT 1 AS there FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = COALESCE(?, DATABASE()) AND TRIGGER_NAME IN (?, ?, ?) LIMIT 1',
                [$trigger->table->getSchema(), ...$names],
            );

            if ($answer->rows() === []) {
                throw new LogicException(sprintf('There is no trigger "%s" of "%s".', $trigger->name, $trigger->table->getName()));
            }
        }

        yield from $this->each($this->mysql->compile($trigger));

        return new Result([], 0);
    }

    /**
     * All of them or none.
     *
     * @return Generator<int, CompiledQuery, Answer, void>
     */
    private function make(CreateTrigger $trigger): Generator
    {
        $queries = $this->mysql->compile($trigger);
        $made = 0;

        try {
            foreach ($queries->statements() as $sql) {
                yield $queries->part($sql);
                ++$made;
            }
        } catch (Throwable $e) {
            $drop = $this->mysql->compile(new DropTrigger($trigger->name, $trigger->table, ifExists: true));
            $names = array_map(static fn (\EugeneErg\Preparer\Enum\Change $c): string => '_' . strtolower($c->value) . '`', array_slice($trigger->changes(), 0, $made));

            foreach ($drop->statements() as $sql) {
                if (array_filter($names, static fn (string $end): bool => str_ends_with($sql, $end)) !== []) {
                    yield from StandardPlanner::quietly($drop->part($sql));
                }
            }

            throw $e;
        }
    }

    /** @return Generator<int, CompiledQuery, Answer, void> */
    private function each(CompiledQuery $query): Generator
    {
        foreach ($query->statements() as $sql) {
            yield $query->part($sql);
        }
    }
}
