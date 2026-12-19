<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Database;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Compiler;
use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Enum\IsolationLevel;
use EugeneErg\Preparer\Query\Statement;
use LogicException;
use PDO;
use PDOException;
use PDOStatement;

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
        return new SchemaReader($this->pdo, $this->compiler->dialect());
    }

    public function compile(Statement $statement): CompiledQuery
    {
        return $this->compiler->compile($statement);
    }

    /**
     * @template T of object
     * @param array<string, int|float|string|bool|null> $bind values for :name parameters left open
     * @param class-string<T>|null $class
     * @return ($class is null ? list<array<string, mixed>> : list<T>)
     */
    public function fetchAll(Statement|CompiledQuery $statement, array $bind = [], ?string $class = null): array
    {
        $compiled = $this->prepare($statement, $bind);
        $result = $this->run($compiled);
        $rows = [];
        $columns = $this->resultTypes($result, $compiled->columns);

        while (($row = $result->fetch(PDO::FETCH_ASSOC)) !== false) {
            /** @var array<string, mixed> $row */
            $typed = Types::row($row, $columns);
            $rows[] = $class === null ? $typed : $this->map($typed, $class);
        }

        return $rows;
    }

    /**
     * The types of the result's columns: ours where the query knows them, otherwise the type the database
     * names in its answer (a column of a table not described: new Table('users')). No query is made for it.
     *
     * @param array<string, SqlType> $known
     * @return array<string, SqlType>
     */
    private function resultTypes(\PDOStatement $result, array $known): array
    {
        $types = $known;
        $dialect = $this->compiler->dialect();

        for ($i = 0, $n = $result->columnCount(); $i < $n; $i++) {
            $meta = $result->getColumnMeta($i);

            if ($meta === false || ($types[(string) $meta['name']] ?? SqlType::Unknown) !== SqlType::Unknown) {
                continue;
            }

            $types[(string) $meta['name']] = $dialect->resultType($meta);
        }

        return $types;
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
        $compiled = $this->prepare($statement, $bind);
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
                $this->rollBack();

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
        $savepoint = array_pop($this->levels);

        if ($savepoint !== null) {
            $this->statement('RELEASE SAVEPOINT ' . $savepoint);

            return;
        }

        $this->levels = [];
        $this->pdo->commit();
    }

    public function rollBack(): void
    {
        $savepoint = array_pop($this->levels);

        if ($savepoint !== null) {
            $this->statement('ROLLBACK TO SAVEPOINT ' . $savepoint);
            $this->statement('RELEASE SAVEPOINT ' . $savepoint);

            return;
        }

        $this->levels = [];

        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function inTransaction(): bool
    {
        return $this->pdo->inTransaction();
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

        return $bind === [] && $compiled->unbound() === [] ? $compiled : $compiled->bind($bind);
    }

    private function run(CompiledQuery $compiled): PDOStatement
    {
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
            throw new QueryException($compiled, $e);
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

    private static function compilerFor(PDO $pdo): Compiler
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        $version = is_string($version) ? $version : '';

        return match ($driver) {
            'pgsql' => new PostgresCompiler(questionMarks: true, version: preg_match('/^\d+(\.\d+)?/', $version, $m) === 1 ? $m[0] : '16.0'),
            'mysql' => str_contains(strtolower($version), 'mariadb')
                ? throw new LogicException('MariaDB is not supported yet: give a Compiler explicitly if you know it fits.')
                : new MySqlCompiler((string) preg_replace('/^(\d+\.\d+\.\d+).*/', '$1', $version)),
            default => throw new LogicException(sprintf('No compiler for PDO driver "%s".', is_string($driver) ? $driver : '?')),
        };
    }
}
