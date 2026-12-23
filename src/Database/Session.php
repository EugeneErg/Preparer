<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Database;

use Closure;
use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Database\Execution\StandardExecution;
use EugeneErg\Preparer\Enum\IsolationLevel;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Plan\Plan;
use EugeneErg\Preparer\Plan\Result;
use EugeneErg\Preparer\Plan\Transaction;
use LogicException;
use PDO;
use PDOException;
use RuntimeException;

/**
 * What is open on a PDO connection now — a transaction, savepoints in it, a cursor — and the queries sent through it.
 * How the database differs in it is asked of its Execution.
 *
 * @internal
 */
final class Session
{
    /** @var list<string|null> what begin() opened, innermost last: null — the transaction, else a savepoint */
    private array $levels = [];

    /** What made the database roll the whole transaction back, though its work here goes on: a deadlock in MySQL. */
    private ?\Throwable $lost = null;

    /** A cursor not read to its end: the connection is its until then (docs/queries.md, streaming). */
    public bool $streaming = false;

    public function __construct(public readonly PDO $pdo, private readonly StandardExecution $execution)
    {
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
     * @param Closure(): T $work
     * @return T
     */
    public function transaction(
        Closure $work,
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
                $result = $work();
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
        $characteristics = array_values(array_filter([
            $isolation === null ? null : 'ISOLATION LEVEL ' . $isolation->value,
            $readOnly ? 'READ ONLY' : null,
        ]));

        $this->checkNotLost();

        if ($this->pdo->inTransaction()) {
            if ($characteristics !== []) {
                throw new LogicException('A transaction is already open: its isolation cannot change.');
            }

            $this->levels[] = $savepoint = 'preparer_' . count($this->levels);
            $this->statement('SAVEPOINT ' . $savepoint);

            return;
        }

        [$before, $after] = $this->execution->characteristics($characteristics);

        if ($before !== null) {
            $this->statement($before);
        }

        $this->pdo->beginTransaction();
        $this->levels = [null];

        if ($after !== null) {
            $this->statement($after);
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

    public function statement(string $sql): void
    {
        $this->send(new CompiledQuery($sql));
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

    /**
     * Carries a plan out: in a transaction of its own where it needs one.
     *
     * @param array<string, int|float|string|bool|null> $bind
     */
    public function perform(Plan $plan, array $bind): Result
    {
        $work = fn (): Result => $plan->run($this->send(...), $bind, $this->inTransaction());

        return $plan->transaction === Transaction::Atomic ? $this->transaction($work) : $work();
    }

    public function send(CompiledQuery $query): PdoAnswer
    {
        $this->checkNotLost();

        if ($this->streaming) {
            throw new LogicException('A cursor of this connection is not read to its end: finish it (or break out of its loop) first.');
        }

        try {
            if (count($query->statements()) > 1) {
                $this->execution->together($this->pdo, $query->statements());

                return new PdoAnswer($this->pdo, null);
            }

            $statement = $this->pdo->prepare($query->sql);

            if ($statement === false) {
                throw new LogicException('PDO could not prepare: ' . implode(' ', $this->pdo->errorInfo()));
            }

            foreach ($query->params as $i => $value) {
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
            $failed = new QueryException($query, $e->getMessage(), (string) ($e->errorInfo[0] ?? $e->getCode()), $e);

            if ($this->levels !== [] && $this->execution->endsTransaction($e)) {
                $this->lost = $failed;
            }

            throw $failed;
        }

        return new PdoAnswer($this->pdo, $statement);
    }
}
