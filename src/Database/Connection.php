<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Database;

use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Compiler;
use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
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

    public function __construct(
        private readonly PDO $pdo,
        ?Compiler $compiler = null,
        private readonly ?RowMapper $mapper = null,
    ) {
        $this->compiler = $compiler ?? self::compilerFor($pdo);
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

        while (($row = $result->fetch(PDO::FETCH_ASSOC)) !== false) {
            /** @var array<string, mixed> $row */
            $typed = Types::row($row, $compiled->columns);
            $rows[] = $class === null ? $typed : $this->map($typed, $class);
        }

        return $rows;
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
            'pgsql' => new PostgresCompiler(questionMarks: true),
            'mysql' => str_contains(strtolower($version), 'mariadb')
                ? throw new LogicException('MariaDB is not supported yet: give a Compiler explicitly if you know it fits.')
                : new MySqlCompiler((string) preg_replace('/^(\d+\.\d+\.\d+).*/', '$1', $version)),
            default => throw new LogicException(sprintf('No compiler for PDO driver "%s".', is_string($driver) ? $driver : '?')),
        };
    }
}
