<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Database;

use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Compiler;
use EugeneErg\Preparer\Database\Execution\MySqlExecution;
use EugeneErg\Preparer\Database\Execution\PostgresExecution;
use EugeneErg\Preparer\Database\Execution\StandardExecution;
use EugeneErg\Preparer\Enum\IsolationLevel;
use EugeneErg\Preparer\Plan\Transaction;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Source\Table;
use LogicException;
use PDO;

/**
 * Runs statements on a PDO connection. The dialect and its version come from the connection itself.
 *
 *     $db = new Connection($pdo);
 *     $rows = $db->fetchAll($query);                 // rows with PHP types
 *     $orders = $db->fetchAll($query, Order::class); // objects, with a RowMapper
 *     $count = $db->execute($update);                // affected rows
 *
 * Values not bound yet (:name left open) are given in $bind.
 */
final class Connection
{
    private readonly Compiler $compiler;

    private readonly StandardExecution $execution;

    private readonly Session $session;

    public function __construct(
        PDO $pdo,
        ?Compiler $compiler = null,
        private readonly ?RowMapper $mapper = null,
    ) {
        [$this->compiler, $this->execution] = self::of($pdo, $compiler);
        $this->session = new Session($pdo, $this->execution);
    }

    /** The schema as the database has it: tables(), table('users') as a Table, schemas(). */
    public function schema(): SchemaReader
    {
        return new SchemaReader($this->session->send(...), $this->compiler->schema());
    }

    /** For the state the connection is in now: a query may be written otherwise in an open transaction (docs/search.md). */
    public function compile(Statement $statement): CompiledQuery
    {
        return $this->compiler->plan($statement)->compile($this->session->send(...), $this->inTransaction());
    }

    /**
     * @template T of object
     * @param array<string, int|float|string|bool|null> $bind values for :name parameters left open
     * @param class-string<T>|null $class
     * @return ($class is null ? list<array<string, mixed>> : list<T>)
     */
    public function fetchAll(Statement|CompiledQuery $statement, array $bind = [], ?string $class = null): array
    {
        $rows = $this->session->perform($this->compiler->plan($statement), $bind)->rows();

        return $class === null ? $rows : array_map(fn (array $row): object => $this->map($row, $class), $rows);
    }

    /**
     * The rows one by one, from one snapshot of the database, not all in memory at once. Until it is read to its end (or the loop is left), the connection is the
     * cursor's: another query through it is an error, not lost rows.
     *
     * @template T of object
     * @param array<string, int|float|string|bool|null> $bind
     * @param class-string<T>|null $class
     * @return ($class is null ? \Generator<int, array<string, mixed>> : \Generator<int, T>)
     */
    public function cursor(Statement|CompiledQuery $statement, array $bind = [], ?string $class = null, int $batch = 1000): \Generator
    {
        if (!$statement instanceof SelectQuery && !$statement instanceof CompiledQuery) {
            throw new LogicException('A cursor reads a SELECT.');
        }

        $compiled = ($statement instanceof CompiledQuery ? $statement : $this->compile($statement))->ready($bind, $this->inTransaction());

        foreach ($this->execution->stream($this->session, $compiled, $this->compiler->schema(), $batch) as $row) {
            yield $class === null ? $row : $this->map($row, $class);
        }
    }

    /**
     * The rows one by one, in portions of $size by a unique, NOT NULL key of the query: WHERE key > the
     * last one ORDER BY key LIMIT $size, again and again. No long transaction and the connection is free
     * between portions — but it is not one snapshot: rows changed meanwhile may come or go.
     *
     * @template T of object
     * @param array<string, int|float|string|bool|null> $bind
     * @param class-string<T>|null $class
     * @return ($class is null ? \Generator<int, array<string, mixed>> : \Generator<int, T>)
     */
    public function chunks(\EugeneErg\Preparer\Query\SelectQuery $query, \EugeneErg\Preparer\Type\AbstractType $by, int $size = 1000, array $bind = [], ?string $class = null): \Generator
    {
        $field = $by->expression;
        $column = $field instanceof \EugeneErg\Preparer\Expression\Field && $field->source instanceof Table
            ? ($field->source->getColumns()[$field->name] ?? null)
            : null;

        if ($column === null || $column->nullable || !($column->primaryKey || $column->unique)) {
            throw new LogicException('chunks() goes by a unique NOT NULL column of a described table; for anything else use cursor().');
        }

        if ($query->getSelect() === []) {
            throw new LogicException('chunks() needs the query\'s select list.');
        }

        $key = 'preparer_key';
        $page = static function (bool $first) use ($query, $by, $size, $key): \EugeneErg\Preparer\Query\SelectQuery {
            $outer = (new \EugeneErg\Preparer\Query\SelectQuery(limit: $size))->from($query);
            // the query's own values, taken out of it by the compiler (objects, not aliases)
            $select = $query->getSelect();
            $select[$key] = $by;
            $outer->select($select)->orderBy($by);

            return $first ? $outer : $outer->where(new \EugeneErg\Preparer\Type\BooleanType(
                new \EugeneErg\Preparer\Expression\Function\Greater($by->expression, new \EugeneErg\Preparer\Expression\Param($key)),
            ));
        };
        $first = $this->compile($page(true));
        $next = $this->compile($page(false));
        $last = null;

        do {
            $rows = $this->fetchAll($last === null ? $first : $next, $last === null ? $bind : [...$bind, $key => $last]);

            foreach ($rows as $row) {
                $last = $row[$key];
                unset($row[$key]);
                yield $class === null ? $row : $this->map($row, $class);
            }
        } while (count($rows) === $size);
    }

    /**
     * The first row, or null.
     *
     * @template T of object
     * @param array<string, int|float|string|bool|null> $bind
     * @param class-string<T>|null $class
     * @return ($class is null ? array<string, mixed>|null : T|null)
     */
    public function fetchOne(Statement|CompiledQuery $statement, array $bind = [], ?string $class = null): array|object|null
    {
        return $this->fetchAll($statement, $bind, $class)[0] ?? null;
    }

    /**
     * The first column of the first row, of its PHP type; null without rows.
     *
     * @param array<string, int|float|string|bool|null> $bind
     */
    public function fetchValue(Statement|CompiledQuery $statement, array $bind = []): mixed
    {
        $row = $this->fetchOne($statement, $bind);

        return $row === null ? null : (array_values($row)[0] ?? null);
    }

    /**
     * INSERT / UPDATE / DELETE: the number of affected rows.
     *
     * @param array<string, int|float|string|bool|null> $bind
     */
    public function execute(Statement|CompiledQuery $statement, array $bind = []): int
    {
        return $this->session->perform($this->compiler->plan($statement), $bind)->count;
    }

    /**
     * Runs $work in a transaction: committed when it returns, rolled back when it throws.
     * Inside another transaction it is a savepoint: its own failure rolls back only its own changes.
     *
     * $attempts: the whole transaction is run again (up to that many times in all) when the database
     * aborts it to resolve a conflict — a serialization failure or a deadlock (SQLSTATE 40001, 40P01).
     * Only for the outermost one: a savepoint cannot be retried alone, the outer transaction is gone.
     *
     * @template T
     * @param callable(self): T $work
     * @return T
     */
    public function transaction(
        callable $work,
        ?IsolationLevel $isolation = null,
        bool $readOnly = false,
        int $attempts = 1,
    ): mixed {
        return $this->session->transaction(fn (): mixed => $work($this), $isolation, $readOnly, $attempts);
    }

    /** Opens a transaction, or a savepoint inside the one already open. Prefer transaction(). */
    public function begin(?IsolationLevel $isolation = null, bool $readOnly = false): void
    {
        $this->session->begin($isolation, $readOnly);
    }

    public function commit(): void
    {
        $this->session->commit();
    }

    public function rollBack(): void
    {
        $this->session->rollBack();
    }

    /** Which database it is, as RawDdl and the bodies of CreateFunction name it: 'postgres', 'mysql'. */
    public function family(): string
    {
        return $this->compiler->schema()->family();
    }

    /**
     * Whether the statement can be a part of a transaction, undone with it. Not in MySQL for DDL and rights: they commit
     * what is open, and execute() refuses them there. Not in PostgreSQL for CREATE INDEX CONCURRENTLY and databases.
     */
    public function isTransactional(Statement $statement): bool
    {
        return $this->compiler->plan($statement)->transaction !== Transaction::Outside;
    }

    /**
     * Whether the statement, run by itself, is done as a whole or not at all. Not so: CREATE INDEX CONCURRENTLY leaves a
     * broken index (SchemaReader::brokenIndexes()), and DDL that takes several statements in MySQL may stop halfway.
     */
    public function isAtomic(Statement $statement): bool
    {
        return $this->compiler->plan($statement)->isAtomic($this->session->send(...));
    }

    public function inTransaction(): bool
    {
        return $this->session->inTransaction();
    }

    /**
     * @template T of object
     * @param array<string, mixed> $row
     * @param class-string<T> $class
     * @return T
     */
    private function map(array $row, string $class): object
    {
        if ($this->mapper === null) {
            throw new LogicException('Rows as objects need a RowMapper, e.g. eugeneerg/preparer-assert.');
        }

        return $this->mapper->map($row, $class);
    }

    /**
     * The one place that asks which database it is.
     *
     * @return array{Compiler, StandardExecution}
     */
    private static function of(PDO $pdo, ?Compiler $compiler): array
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        // a compiler given remembers what it has read of the database: a copy, as another connection may be to another
        return match (true) {
            $driver === 'pgsql' => [$compiler === null ? PostgresExecution::compiler($pdo) : clone $compiler, new PostgresExecution()],
            $driver === 'mysql' => [$compiler === null ? MySqlExecution::compiler($pdo) : clone $compiler, new MySqlExecution()],
            $compiler !== null => [clone $compiler, new StandardExecution()],
            default => throw new LogicException(sprintf('No compiler for PDO driver "%s".', is_string($driver) ? $driver : '?')),
        };
    }
}
