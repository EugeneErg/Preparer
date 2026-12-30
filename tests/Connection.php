<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Compiler;
use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Plan\Answer;
use EugeneErg\Preparer\Plan\Result;
use EugeneErg\Preparer\Plan\Transaction;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Schema\SchemaReader;
use PDO;
use PDOException;

/**
 * Runs plans on real databases for the tests of this package, which knows no driver: as little as that takes. The one to
 * use is eugeneerg/preparer-pdo; its tests are about the connection, these about the queries.
 */
final class Connection
{
    private readonly Compiler $compiler;

    private readonly string $version;

    private int $savepoints = 0;

    public function __construct(private readonly PDO $pdo, ?Compiler $compiler = null)
    {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        $version = is_string($version) && preg_match('/^\d+(\.\d+)+/', $version, $m) === 1 ? $m[0] : throw new \LogicException('No version.');
        $this->version = $version;
        $this->compiler = $compiler ?? ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? new MySqlCompiler($version) : new PostgresCompiler(true, $version));
    }

    public function schema(): SchemaReader
    {
        return new SchemaReader($this->send(...), $this->compiler->schema());
    }

    public function family(): string
    {
        return $this->compiler->schema()->family();
    }

    /** The server is PostgreSQL older than this version. */
    public function isPostgresBefore(string $version): bool
    {
        return $this->family() !== 'mysql' && version_compare($this->version, $version, '<');
    }

    public function compile(Statement $statement): CompiledQuery
    {
        return $this->compiler->plan($statement)->compile($this->send(...), $this->inTransaction());
    }

    /**
     * @param array<string, int|float|string|bool|list<mixed>|null> $bind
     * @return list<array<string, mixed>>
     */
    public function fetchAll(Statement|CompiledQuery $statement, array $bind = []): array
    {
        return $this->run($statement, $bind)->rows();
    }

    /**
     * @param array<string, int|float|string|bool|list<mixed>|null> $bind
     * @return array<string, mixed>|null
     */
    public function fetchOne(Statement|CompiledQuery $statement, array $bind = []): ?array
    {
        return $this->fetchAll($statement, $bind)[0] ?? null;
    }

    /** @param array<string, int|float|string|bool|list<mixed>|null> $bind */
    public function fetchValue(Statement|CompiledQuery $statement, array $bind = []): mixed
    {
        return array_values($this->fetchOne($statement, $bind) ?? [null])[0];
    }

    /** @param array<string, int|float|string|bool|list<mixed>|null> $bind */
    public function execute(Statement|CompiledQuery $statement, array $bind = []): int
    {
        return $this->run($statement, $bind)->count;
    }

    /**
     * @template T
     * @param \Closure(self): T $work
     * @return T
     */
    public function transaction(\Closure $work): mixed
    {
        $savepoint = $this->inTransaction() ? 'test_' . ++$this->savepoints : null;
        $savepoint === null ? $this->pdo->beginTransaction() : $this->pdo->exec('SAVEPOINT ' . $savepoint);

        try {
            $result = $work($this);
        } catch (\Throwable $e) {
            $savepoint === null ? $this->pdo->rollBack() : $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);

            throw $e;
        }

        $savepoint === null ? $this->pdo->commit() : $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);

        return $result;
    }

    public function begin(): void
    {
        $this->pdo->beginTransaction();
    }

    public function commit(): void
    {
        $this->pdo->commit();
    }

    public function rollBack(): void
    {
        $this->pdo->rollBack();
    }

    public function inTransaction(): bool
    {
        return $this->pdo->inTransaction();
    }

    public function isTransactional(Statement $statement): bool
    {
        return $this->compiler->plan($statement)->transaction !== Transaction::Outside;
    }

    public function isAtomic(Statement $statement): bool
    {
        return $this->compiler->plan($statement)->isAtomic($this->send(...));
    }

    /** @param array<string, int|float|string|bool|list<mixed>|null> $bind */
    private function run(Statement|CompiledQuery $statement, array $bind): Result
    {
        $plan = $this->compiler->plan($statement);
        $run = fn (): Result => $plan->run($this->send(...), $bind, $this->inTransaction());

        return $plan->transaction === Transaction::Atomic ? $this->transaction($run) : $run();
    }

    private function send(CompiledQuery $query): Answer
    {
        try {
            if (count($query->statements()) > 1) {
                $this->pdo->exec($query->sql);

                return new PdoAnswer($this->pdo, null);
            }

            $statement = $this->pdo->prepare($query->sql);

            foreach ($query->params as $i => $value) {
                $statement->bindValue($i + 1, $value, match (true) {
                    is_int($value) => PDO::PARAM_INT,
                    is_bool($value) => PDO::PARAM_BOOL,
                    $value === null => PDO::PARAM_NULL,
                    default => PDO::PARAM_STR,
                });
            }

            $statement->execute();
        } catch (PDOException $e) {
            throw new QueryException($query, $e->getMessage(), (string) ($e->errorInfo[0] ?? $e->getCode()), $e);
        }

        return new PdoAnswer($this->pdo, $statement);
    }
}
