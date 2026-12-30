<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Planning;

use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Compiler;
use EugeneErg\Preparer\Plan\Answer;
use EugeneErg\Preparer\Plan\Plan;
use EugeneErg\Preparer\Plan\Result;
use EugeneErg\Preparer\Plan\Transaction;
use EugeneErg\Preparer\Query\Explain;
use EugeneErg\Preparer\Query\LockTable;
use EugeneErg\Preparer\Query\Statement;
use Generator;
use LogicException;
use Throwable;

/**
 * How a statement is carried out: its queries, one after another, as plans say (Plan\Plan). A database that needs more
 * than its text for some of them has a planner of its own over this one (docs/placement.md, §5a).
 *
 * @internal
 */
abstract class StandardPlanner
{
    public function __construct(protected readonly Compiler $compiler)
    {
    }

    abstract public function plan(Statement|CompiledQuery $statement): Plan;

    /**
     * @param array<string, int|float|string|bool|\BackedEnum|\DateTimeInterface|\DateInterval|list<mixed>|null> $bind
     *
     * @return Generator<int, CompiledQuery, Answer, Result>
     */
    public function steps(Statement|CompiledQuery $statement, ?CompiledQuery $compiled, array $bind, bool $inTransaction): Generator
    {
        if ($statement instanceof LockTable && !$inTransaction) {
            throw new LogicException('LOCK TABLE holds till the end of the transaction, and none is open: it would be free again at once (docs/locks.md).');
        }

        $query = (yield from $this->text($statement, $compiled, $inTransaction))->ready($bind, $inTransaction);

        if ($statement instanceof Explain) {
            // a line in a row, or all in one
            $lines = array_map(static fn (array $row): string => (string) (is_scalar($line = array_values($row)[0] ?? '') ? $line : ''), (yield $query)->rows());

            return new Result([[Explain::PLAN => $query->hidden(rtrim(implode("\n", $lines)))]], 0);
        }

        if ($statement instanceof LockTable) {
            yield from $this->several($query);

            return new Result([], 0); // MySQL answers with what it has read
        }

        return count($query->statements()) === 1
            ? Result::of(yield $query, $query, $this->compiler->schema())
            : yield from $this->several($query);
    }

    /**
     * The text of the statement, with what the database has to be asked for it.
     *
     * @return Generator<int, CompiledQuery, Answer, CompiledQuery>
     */
    public function text(Statement|CompiledQuery $statement, ?CompiledQuery $compiled, bool $inTransaction): Generator
    {
        yield from [];

        return $compiled ?? ($statement instanceof CompiledQuery ? $statement : $this->compiler->compile($statement));
    }

    /** @return Generator<int, CompiledQuery, Answer, bool> */
    public function isAtomic(Statement|CompiledQuery $statement, ?CompiledQuery $compiled): Generator
    {
        yield from [];

        return true;
    }

    /**
     * Several statements for one: DDL a dialect splits. One that puts back what those before it have set is run though
     * they fail.
     *
     * @return Generator<int, CompiledQuery, Answer, Result>
     */
    protected function several(CompiledQuery $query): Generator
    {
        $statements = array_map(static fn (string $sql): CompiledQuery => $query->part($sql), $query->statements());

        foreach ($statements as $i => $statement) {
            try {
                yield $statement;
            } catch (Throwable $e) {
                foreach (array_slice($statements, $i + 1) as $left) {
                    if ($this->putsBack($left->sql)) {
                        yield from self::quietly($left);
                    }
                }

                throw $e;
            }
        }

        return new Result([], 0);
    }

    protected function putsBack(string $sql): bool
    {
        return false;
    }

    /**
     * After a failure: what went wrong first is told, not that it could not be cleaned up.
     *
     * @return Generator<int, CompiledQuery, Answer, void>
     */
    public static function quietly(CompiledQuery ...$queries): Generator
    {
        try {
            foreach (array_values($queries) as $query) {
                yield $query;
            }
        } catch (Throwable) {
            // see above
        }
    }
}
