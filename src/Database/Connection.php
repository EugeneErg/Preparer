<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Database;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Compiler;
use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Compiler\MySqlReturning;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Enum\IsolationLevel;
use EugeneErg\Preparer\Ddl\DdlStatement;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\MergeQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Source\Table;
use LogicException;
use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;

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

    /** @var list<string|null> what begin() opened, innermost last: null — the transaction, else a savepoint */
    private array $levels = [];

    /** What made the database roll the whole transaction back, though its work here goes on: a deadlock in MySQL. */
    private ?\Throwable $lost = null;

    /** A cursor not read to its end: the connection is its until then (docs/queries.md, streaming). */
    private bool $streaming = false;

    private int $cursors = 0;

    /** @var array<string, Table> tables that are not described, as the database has them */
    private array $known = [];

    public function __construct(
        private readonly PDO $pdo,
        ?Compiler $compiler = null,
        private readonly ?RowMapper $mapper = null,
    ) {
        $this->compiler = $compiler ?? self::compilerFor($pdo);
    }

    /** The schema as the database has it: tables(), table('users') as a Table, schemas(). */
    public function schema(): SchemaReader
    {
        return new SchemaReader($this->pdo, $this->compiler->schema());
    }

    /**
     * In an open transaction MySQL's full-text search reads the text itself: its index sees only committed
     * rows (docs/search.md). A query compiled here is for the state the connection is in now.
     */
    public function compile(Statement $statement): CompiledQuery
    {
        $compiler = $this->compiler instanceof MySqlCompiler && $this->pdo->inTransaction() ? $this->compiler->inTransaction() : $this->compiler;

        return $compiler->compile($statement);
    }

    /**
     * @template T of object
     * @param array<string, int|float|string|bool|null> $bind values for :name parameters left open
     * @param class-string<T>|null $class
     * @return ($class is null ? list<array<string, mixed>> : list<T>)
     */
    public function fetchAll(Statement|CompiledQuery $statement, array $bind = [], ?string $class = null): array
    {
        if ($statement instanceof Statement && $this->returnsByParts($statement)) {
            $rows = $this->returned($statement, $bind);

            return $class === null ? $rows : array_map(fn (array $row): object => $this->map($row, $class), $rows);
        }

        try {
            $compiled = $this->prepare($statement, $bind);
        } catch (PlacementException $e) {
            $this->byParts($e);
            assert($statement instanceof Statement);

            return $this->changing($statement, $bind, fn (PDOStatement $r, CompiledQuery $c): array => $this->rows($r, $c, $class));
        }

        return $this->rows($this->run($compiled), $compiled, $class);
    }

    /**
     * @template T of object
     * @param class-string<T>|null $class
     * @return ($class is null ? list<array<string, mixed>> : list<T>)
     */
    private function rows(PDOStatement $result, CompiledQuery $compiled, ?string $class): array
    {
        $rows = [];
        $columns = $this->resultTypes($result, $compiled->columns);

        while (($row = $result->fetch(PDO::FETCH_ASSOC)) !== false) {
            /** @var array<string, mixed> $row */
            $typed = Types::row($row, $columns);
            $rows[] = $class === null ? $typed : $this->map($typed, $class);
        }

        return $rows;
    }

    /** @phpstan-assert-if-true InsertQuery|ModifyingQuery $statement */
    private function returnsByParts(Statement $statement): bool
    {
        return $this->compiler instanceof MySqlCompiler && ($statement instanceof InsertQuery || $statement instanceof ModifyingQuery) && $statement->getReturning() !== [];
    }

    /**
     * RETURNING where the database has none: the change and what reads its rows, in one transaction (docs/returning.md).
     *
     * @param array<string, int|float|string|bool|null> $bind
     *
     * @return list<array<string, mixed>>
     */
    private function returned(InsertQuery|ModifyingQuery $statement, array $bind): array
    {
        $compiler = $this->compiler instanceof MySqlCompiler ? $this->compiler : throw new LogicException('MySQL only.');

        if ($statement instanceof InsertQuery && MySqlReturning::onlyNumber($statement, $this->knownTable($statement))) {
            $this->run($this->prepare($statement->withoutReturning(), $bind));
            $number = $this->pdo->lastInsertId();

            if ($number === false || $number === '0') {
                throw new LogicException(sprintf('The database has given no number to the row of "%s": its column is not AUTO_INCREMENT, though it is described so.', $statement->into->getName()));
            }

            return [Types::row(array_fill_keys(array_keys($statement->getReturning()), $number), array_fill_keys(array_keys($statement->getReturning()), SqlType::Integer))];
        }

        return $this->transaction(function () use ($compiler, $statement, $bind): array {
            $plan = $this->plan($compiler, $statement, $bind);
            $result = [];

            foreach ($plan->rows($statement, $this->knownTable($statement)) as [$read, $rows, $compiled]) {
                $columns = $this->resultTypes($read, $compiled->columns);

                foreach ($rows as $row) {
                    $result[] = Types::row(array_intersect_key($row, $statement->getReturning()), $columns);
                }
            }

            $plan->finish();

            return $result;
        });
    }

    /**
     * WITH d AS (DELETE … RETURNING …) where the database has none: the changes, then the statement (docs/returning.md).
     *
     * @template T
     * @param array<string, int|float|string|bool|null> $bind
     * @param \Closure(PDOStatement, CompiledQuery): T $read before the rows deleted are gone
     * @return T
     */
    private function changing(Statement $statement, array $bind, \Closure $read): mixed
    {
        $compiler = $this->compiler instanceof MySqlCompiler ? $this->compiler : throw new LogicException('MySQL only.');

        return $this->transaction(function () use ($compiler, $statement, $bind, $read): mixed {
            $plan = $this->plan($compiler, $statement, $bind);
            $compiled = $plan->compile($statement)->bind($bind);
            $result = $read($this->run($compiled), $compiled);
            $plan->finish();

            return $result;
        });
    }

    /** @param array<string, int|float|string|bool|null> $bind */
    private function plan(MySqlCompiler $compiler, Statement $statement, array $bind): MySqlReturning
    {
        $plan = $compiler->returning(fn (CompiledQuery $q): PDOStatement => $this->run($q->bind($bind)), fn (): int => (int) $this->pdo->lastInsertId());
        $plan->begin($statement, $this->knownTable(...));

        return $plan;
    }

    /** The table changed; not described — its keys as the database has them. */
    private function knownTable(InsertQuery|ModifyingQuery|MergeQuery $statement): Table
    {
        $table = $statement instanceof InsertQuery || $statement instanceof MergeQuery ? $statement->into : $statement->target;

        return $table->getColumns() !== [] ? $table : $this->known[$table->getSchema() . '.' . $table->getName()] ??= $this->schema()->table($table->getName(), $table->getSchema()) ?? $table;
    }

    /** What the database does not take in one statement, though Connection can do it by a few. */
    private function byParts(PlacementException $e): void
    {
        if (!$this->compiler instanceof MySqlCompiler || $e->error !== PlacementError::ReturningNotSupported) {
            throw $e;
        }
    }

    /**
     * The types of the result's columns: ours where the query knows them, otherwise the type the database
     * names in its answer (a column of a table not described: new Table('users')). No query is made for it.
     *
     * @param array<string, SqlType|\EugeneErg\Preparer\Expression\ArrayOf|\EugeneErg\Preparer\Expression\RangeOf|\EugeneErg\Preparer\Schema\ColumnType> $known
     * @return array<string, SqlType|\EugeneErg\Preparer\Expression\ArrayOf|\EugeneErg\Preparer\Expression\RangeOf|\EugeneErg\Preparer\Schema\ColumnType>
     */
    private function resultTypes(\PDOStatement $result, array $known): array
    {
        $types = $known;
        $reading = $this->compiler->schema();

        for ($i = 0, $n = $result->columnCount(); $i < $n; $i++) {
            $meta = $result->getColumnMeta($i);

            if ($meta === false || ($types[(string) $meta['name']] ?? SqlType::Unknown) !== SqlType::Unknown) {
                continue;
            }

            $types[(string) $meta['name']] = $reading->resultType($meta);
        }

        return $types;
    }

    /**
     * The rows one by one, from one snapshot of the database, not all in memory at once. PostgreSQL: a
     * server cursor read $batch rows at a time inside a transaction (the one open, or its own); MySQL: the
     * result streamed unbuffered. Until it is read to its end (or the loop is left), the connection is the
     * cursor's: another query through it is an error, not lost rows.
     *
     * @template T of object
     * @param array<string, int|float|string|bool|null> $bind
     * @param class-string<T>|null $class
     * @return ($class is null ? \Generator<int, array<string, mixed>> : \Generator<int, T>)
     */
    public function cursor(Statement|CompiledQuery $statement, array $bind = [], ?string $class = null, int $batch = 1000): \Generator
    {
        $compiled = $this->prepare($statement, $bind);

        if (!$statement instanceof SelectQuery && !$statement instanceof CompiledQuery) {
            throw new LogicException('A cursor reads a SELECT.');
        }

        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            // on the connection, not the statement: the statement option does not stream with emulated prepares
            $buffered = $this->pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
            $this->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);

            try {
                $result = $this->run($compiled);
            } finally {
                $this->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered);
            }

            $this->streaming = true;

            try {
                $types = $this->resultTypes($result, $compiled->columns);

                while (($row = $result->fetch(PDO::FETCH_ASSOC)) !== false) {
                    /** @var array<string, mixed> $row */
                    $typed = Types::row($row, $types);
                    yield $class === null ? $typed : $this->map($typed, $class);
                }
            } finally {
                $result->closeCursor();
                $this->streaming = false;
            }

            return;
        }

        $name = 'preparer_cursor_' . ++$this->cursors;
        $own = !$this->pdo->inTransaction();

        if ($own) {
            $this->begin(readOnly: true);
        }

        $done = false;

        try {
            $this->run(new CompiledQuery('DECLARE ' . $name . ' NO SCROLL CURSOR FOR ' . $compiled->sql, $compiled->params));
            $fetch = new CompiledQuery(sprintf('FETCH %d FROM %s', max(1, $batch), $name), [], $compiled->columns);

            while (true) {
                $result = $this->run($fetch);
                $types = $this->resultTypes($result, $compiled->columns);
                $count = 0;
                $this->streaming = true;

                try {
                    while (($row = $result->fetch(PDO::FETCH_ASSOC)) !== false) {
                        $count++;
                        /** @var array<string, mixed> $row */
                        $typed = Types::row($row, $types);
                        yield $class === null ? $typed : $this->map($typed, $class);
                    }
                } finally {
                    $this->streaming = false;
                }

                if ($count < $batch) {
                    break;
                }
            }

            $this->statement('CLOSE ' . $name);
            $done = true;
        } finally {
            if ($own) {
                $done ? $this->commit() : $this->rollBack(); // left early: the cursor goes with the transaction
            } elseif (!$done && $this->pdo->inTransaction()) {
                try {
                    $this->statement('CLOSE ' . $name);
                } catch (\Throwable) {
                    // the transaction is failed already; it closes the cursor itself
                }
            }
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
        if ($statement instanceof Statement && $this->returnsByParts($statement)) {
            return count($this->returned($statement, $bind));
        }

        if ($statement instanceof MergeQuery && $this->compiler instanceof MySqlCompiler) {
            $compiler = $this->compiler;

            return $this->transaction(fn (): int => $compiler->merging(fn (CompiledQuery $q): PDOStatement => $this->run($q->bind($bind)))->merge($statement, $this->knownTable($statement)));
        }

        if ($statement instanceof DdlStatement) {
            $this->known = [];
        }

        try {
            $compiled = $this->prepare($statement, $bind);
        } catch (PlacementException $e) {
            $this->byParts($e);
            assert($statement instanceof Statement);

            return $this->changing($statement, $bind, static fn (PDOStatement $r): int => $r->rowCount());
        }

        $statements = $compiled->statements();

        if (count($statements) === 1) {
            return $this->run($compiled)->rowCount();
        }

        // Several statements for one (DDL a dialect splits): together, where the database can roll DDL back.
        $own = !$this->pdo->inTransaction() && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';

        if ($own) {
            $this->pdo->beginTransaction();
        }

        try {
            foreach ($statements as $sql) {
                $this->run(new CompiledQuery($sql));
            }

            if ($own) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own) {
                $this->pdo->rollBack();
            }

            throw $e;
        }

        return 0;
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
        if ($this->pdo->inTransaction() && ($isolation !== null || $readOnly || $attempts > 1)) {
            throw new LogicException('Isolation, read-only and retries are set on the outermost transaction only.');
        }

        for ($attempt = 1; ; ++$attempt) {
            $this->begin($isolation, $readOnly);

            try {
                $result = $work($this);
                $this->commit();

                return $result;
            } catch (\Throwable $e) {
                try {
                    $this->rollBack();
                } catch (\Throwable) {
                    $this->lost = $this->levels === [] ? null : $e;

                    throw $e; // what went wrong first, not that it cannot be undone
                }

                if ($attempt >= $attempts || !self::isConflict($e)) {
                    throw $e;
                }
            }
        }
    }

    /** Opens a transaction, or a savepoint inside the one already open. Prefer transaction(). */
    public function begin(?IsolationLevel $isolation = null, bool $readOnly = false): void
    {
        $characteristics = array_filter([
            $isolation === null ? null : 'ISOLATION LEVEL ' . $isolation->value,
            $readOnly ? 'READ ONLY' : null,
        ]);

        $this->checkNotLost();

        if ($this->pdo->inTransaction()) {
            if ($characteristics !== []) {
                throw new LogicException('A transaction is already open: its isolation cannot change.');
            }

            $this->levels[] = $savepoint = 'preparer_' . count($this->levels);
            $this->statement('SAVEPOINT ' . $savepoint);

            return;
        }

        $postgres = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
        $set = 'SET TRANSACTION ' . implode(', ', $characteristics);

        if (!$postgres && $characteristics !== []) {
            $this->statement($set); // MySQL: for the next transaction
        }

        $this->pdo->beginTransaction();
        $this->levels = [null];

        if ($postgres && $characteristics !== []) {
            $this->statement(str_replace(', ', ' ', $set)); // PostgreSQL: first thing inside it
        }
    }

    public function commit(): void
    {
        $savepoint = $this->levels[count($this->levels) - 1] ?? null;

        if ($savepoint !== null) {
            $this->statement('RELEASE SAVEPOINT ' . $savepoint);
            array_pop($this->levels);

            return;
        }

        $this->levels = [];

        try {
            $this->checkNotLost();
        } catch (RuntimeException $e) {
            $this->rollBack(); // over either way

            throw $e;
        }

        $this->pdo->commit();
    }

    public function rollBack(): void
    {
        $savepoint = array_pop($this->levels);

        // the savepoints are gone with the transaction: nothing is left to roll back
        if ($this->lost !== null && $savepoint !== null) {
            $this->lost = $this->levels === [] ? null : $this->lost;

            return;
        }

        if ($savepoint !== null) {
            $this->statement('ROLLBACK TO SAVEPOINT ' . $savepoint);
            $this->statement('RELEASE SAVEPOINT ' . $savepoint);

            return;
        }

        $this->levels = [];
        $this->lost = null;

        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function inTransaction(): bool
    {
        return $this->pdo->inTransaction();
    }

    /** A query of a transaction that is no more would be committed by itself, without what was before it. */
    private function checkNotLost(): void
    {
        if ($this->lost !== null) {
            throw new RuntimeException(
                'The database has rolled the whole transaction back, not the last savepoint only: nothing more can be done in it. Let the exception through to the outermost transaction(), which can run it again (attempts).',
                0,
                $this->lost,
            );
        }
    }

    private function statement(string $sql): void
    {
        $this->run(new CompiledQuery($sql));
    }

    private static function isConflict(\Throwable $e): bool
    {
        for (; $e !== null; $e = $e->getPrevious()) {
            $state = $e instanceof QueryException ? $e->sqlState() : ($e instanceof PDOException ? (string) ($e->errorInfo[0] ?? $e->getCode()) : null);

            if (in_array($state, ['40001', '40P01'], true)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, int|float|string|bool|null> $bind */
    private function prepare(Statement|CompiledQuery $statement, array $bind): CompiledQuery
    {
        $compiled = $statement instanceof CompiledQuery ? $statement : $this->compile($statement);

        if ($compiled->searchSeesUncommitted === false && $this->pdo->inTransaction()) {
            throw new LogicException('This query was compiled outside a transaction: its full-text search would not find rows the '
                . 'transaction has not committed yet (docs/search.md). Pass the query itself, or compile it inside the transaction.');
        }

        return $bind === [] && $compiled->unbound() === [] ? $compiled : $compiled->bind($bind);
    }

    private function run(CompiledQuery $compiled): PDOStatement
    {
        $this->checkNotLost();

        if ($this->streaming) {
            throw new LogicException('A cursor of this connection is not read to its end: finish it (or break out of its loop) first.');
        }

        try {
            $statement = $this->pdo->prepare($compiled->sql);

            if ($statement === false) {
                throw new LogicException('PDO could not prepare: ' . implode(' ', $this->pdo->errorInfo()));
            }

            foreach ($compiled->params as $i => $value) {
                if (!is_scalar($value) && $value !== null) {
                    throw new LogicException('A parameter is still unbound.');
                }

                $statement->bindValue($i + 1, $value, match (true) {
                    is_int($value) => PDO::PARAM_INT,
                    is_bool($value) => PDO::PARAM_BOOL,
                    $value === null => PDO::PARAM_NULL,
                    default => PDO::PARAM_STR,
                });
            }

            if (!$statement->execute()) {
                throw new LogicException('The statement failed: ' . implode(' ', $statement->errorInfo()));
            }
        } catch (PDOException $e) {
            $failed = new QueryException($compiled, $e);

            // a deadlock in MySQL; PDO still takes the transaction for open, the server says so only with its next answer
            if ($this->levels !== [] && ($e->errorInfo[1] ?? null) === 1213 && $this->compiler instanceof MySqlCompiler) {
                $this->lost = $failed;
            }

            throw $failed;
        }

        return $statement;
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
     * The words the server's full-text indexes keep, from its settings (docs/search.md): a word outside them
     * is never found, so a search with one is refused rather than finding nothing.
     *
     * @return array{int, int}
     */
    private static function searchWords(PDO $pdo): array
    {
        try {
            $statement = $pdo->query('SELECT @@innodb_ft_min_token_size, @@innodb_ft_max_token_size');
            $row = $statement === false ? false : $statement->fetch(PDO::FETCH_NUM);
        } catch (\PDOException) {
            $row = false;
        }

        return is_array($row) && is_numeric($row[0] ?? null) && is_numeric($row[1] ?? null) ? [(int) $row[0], (int) $row[1]] : [3, 84];
    }

    private static function compilerFor(PDO $pdo): Compiler
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        $version = is_string($version) ? $version : '';

        return match ($driver) {
            'pgsql' => new PostgresCompiler(questionMarks: true, version: preg_match('/^\d+(\.\d+)?/', $version, $m) === 1 ? $m[0] : '16.0'),
            'mysql' => str_contains(strtolower($version), 'mariadb')
                ? throw new LogicException('MariaDB is not supported yet: give a Compiler explicitly if you know it fits.')
                : new MySqlCompiler((string) preg_replace('/^(\d+\.\d+\.\d+).*/', '$1', $version), self::searchWords($pdo)),
            default => throw new LogicException(sprintf('No compiler for PDO driver "%s".', is_string($driver) ? $driver : '?')),
        };
    }
}
