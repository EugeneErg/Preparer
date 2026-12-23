<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Database\Execution;

use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Compiler;
use EugeneErg\Preparer\Compiler\Dialect\SchemaReading;
use EugeneErg\Preparer\Database\Results;
use EugeneErg\Preparer\Database\SchemaReader;
use EugeneErg\Preparer\Database\Session;
use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\ColumnChange;
use EugeneErg\Preparer\Ddl\CreateDatabase;
use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Ddl\DropDatabase;
use EugeneErg\Preparer\Query\Statement;
use LogicException;
use PDOException;
use PDOStatement;

/**
 * How a statement is carried out: compiled and sent, its answer read. A database that needs more than that for some of
 * them — several queries for one, a cursor of its own — has a class of its own over this one (docs/placement.md, §5a).
 *
 * @internal
 */
class StandardExecution
{
    protected readonly Results $results;

    public function __construct(private readonly Compiler $compiler)
    {
        $this->results = new Results($compiler->schema());
    }

    public function reading(): SchemaReading
    {
        return $this->compiler->schema();
    }

    public function compile(Session $session, Statement $statement): CompiledQuery
    {
        return $this->compiler->compile($this->known($session, $statement));
    }

    /**
     * A column's type changed: what kept the old one — a CHECK, an enum — goes with it, so a table not described is
     * read from the database (docs/ddl.md).
     */
    protected function known(Session $session, Statement $statement): Statement
    {
        if (!$statement instanceof AlterTable || $statement->table->getColumns() !== []
            || array_filter($statement->getColumnChanges(), static fn (ColumnChange $c): bool => $c->type !== null) === []) {
            return $statement;
        }

        $table = (new SchemaReader($session->pdo, $this->reading()))->table($statement->table->getName(), $statement->table->getSchema());

        return $table === null ? $statement : $statement->of($table);
    }

    /** @param array<string, int|float|string|bool|null> $bind */
    public function prepare(Session $session, Statement|CompiledQuery $statement, array $bind): CompiledQuery
    {
        $compiled = $statement instanceof CompiledQuery ? $statement : $this->compile($session, $statement);

        if ($compiled->searchSeesUncommitted === false && $session->inTransaction()) {
            throw new LogicException('This query was compiled outside a transaction: its full-text search would not find rows the '
                . 'transaction has not committed yet (docs/search.md). Pass the query itself, or compile it inside the transaction.');
        }

        return $bind === [] && $compiled->unbound() === [] ? $compiled : $compiled->bind($bind);
    }

    /**
     * The rows a statement returns.
     *
     * @param array<string, int|float|string|bool|null> $bind
     *
     * @return list<array<string, mixed>>
     */
    public function fetch(Session $session, Statement|CompiledQuery $statement, array $bind): array
    {
        $compiled = $this->prepare($session, $statement, $bind);

        return $this->results->all($session->run($compiled), $compiled);
    }

    /**
     * How many rows a statement changes.
     *
     * @param array<string, int|float|string|bool|null> $bind
     */
    public function change(Session $session, Statement|CompiledQuery $statement, array $bind): int
    {
        $compiled = $this->prepare($session, $statement, $bind);
        $statements = $compiled->statements();

        if (count($statements) === 1) {
            return $session->run($compiled)->rowCount();
        }

        $this->several($session, $statements);

        return 0;
    }

    /**
     * Several statements for one: DDL a dialect splits.
     *
     * @param list<string> $statements
     */
    protected function several(Session $session, array $statements): void
    {
        foreach ($statements as $sql) {
            $session->statement($sql);
        }
    }

    /**
     * The rows of a SELECT one by one, not all in memory at once.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function stream(Session $session, CompiledQuery $query, int $batch): \Generator
    {
        yield from $this->streamed($session, $session->run($query), $query);
    }

    /** @return \Generator<int, array<string, mixed>> */
    protected function streamed(Session $session, PDOStatement $result, CompiledQuery $query): \Generator
    {
        $session->streaming = true;

        try {
            yield from $this->results->each($result, $query);
        } finally {
            $result->closeCursor();
            $session->streaming = false;
        }
    }

    /**
     * How a transaction is told its isolation level: a command before it, a command first in it. The standard's is for
     * the next transaction.
     *
     * @param list<string> $characteristics
     *
     * @return array{?string, ?string}
     */
    public function characteristics(array $characteristics): array
    {
        return [$characteristics === [] ? null : 'SET TRANSACTION ' . implode(', ', $characteristics), null];
    }

    public function isTransactional(Statement $statement): bool
    {
        return !($statement instanceof CreateIndex && $statement->concurrently || $statement instanceof CreateDatabase || $statement instanceof DropDatabase);
    }

    public function isAtomic(Session $session, Statement $statement): bool
    {
        return !($statement instanceof CreateIndex && $statement->concurrently);
    }

    /** Whether after this failure the whole transaction is gone, not the statement or the last savepoint only. */
    public function endsTransaction(PDOException $failure): bool
    {
        return false;
    }
}
