<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Database\Execution;

use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Compiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Database\QueryException;
use EugeneErg\Preparer\Database\Session;
use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Query\Statement;
use PDO;

/** @internal */
final class PostgresExecution extends StandardExecution
{
    private int $cursors = 0;

    public static function of(PDO $pdo, ?Compiler $compiler): self
    {
        $version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);

        return new self($compiler ?? new PostgresCompiler(
            questionMarks: true,
            version: is_string($version) && preg_match('/^\d+(\.\d+)?/', $version, $m) === 1 ? $m[0] : '16.0',
        ));
    }

    public function change(Session $session, Statement|CompiledQuery $statement, array $bind): int
    {
        return $statement instanceof CreateIndex && $statement->concurrently && !$session->inTransaction()
            ? $this->concurrently($session, $statement)
            : parent::change($session, $statement, $bind);
    }

    /**
     * CREATE INDEX CONCURRENTLY leaves an index that serves nothing when it fails (docs/ddl.md): dropped at once, or before
     * the next try when the connection was lost.
     */
    private function concurrently(Session $session, CreateIndex $statement): int
    {
        $this->dropBroken($session, $statement);

        try {
            return parent::change($session, $statement, []);
        } catch (QueryException $e) {
            // the name is taken: not by what this try has left
            if ($e->sqlState() !== '42P07') {
                try {
                    $this->dropBroken($session, $statement);
                } catch (\Throwable) {
                    // what went wrong first is told; the next try drops it
                }
            }

            throw $e;
        }
    }

    /** The broken index of that name on that table, unless somebody is building it now or it cannot be known. */
    private function dropBroken(Session $session, CreateIndex $statement): void
    {
        $schema = $statement->table->getSchema();
        // a session of another user shows that it builds, not what: its index_relid is NULL
        $found = $session->run(new CompiledQuery(
            "SELECT n.nspname AS schema FROM pg_index ix JOIN pg_class i ON i.oid = ix.indexrelid JOIN pg_namespace n ON n.oid = i.relnamespace
                JOIN pg_class t ON t.oid = ix.indrelid
                WHERE NOT ix.indisvalid AND i.relkind = 'i' AND i.relname = ? AND t.relname = ? AND n.nspname = COALESCE(CAST(? AS text), current_schema())
                    AND NOT EXISTS (SELECT 1 FROM pg_stat_progress_create_index p WHERE p.datname = current_database() AND (p.index_relid IS NULL OR p.index_relid = i.oid))",
            [$statement->name, $statement->table->getName(), $schema],
        ))->fetch(PDO::FETCH_NUM);

        if (is_array($found) && is_string($found[0])) {
            $quote = static fn (string $name): string => '"' . str_replace('"', '""', $name) . '"';
            $session->statement('DROP INDEX CONCURRENTLY IF EXISTS ' . $quote($found[0]) . '.' . $quote($statement->name));
        }
    }

    /** Together: PostgreSQL rolls DDL back. */
    protected function several(Session $session, array $statements): void
    {
        $session->inTransaction()
            ? parent::several($session, $statements)
            : $session->transaction(fn () => parent::several($session, $statements));
    }

    /** By a server cursor, $batch rows at a time, inside a transaction: the one open, or its own. */
    public function stream(Session $session, CompiledQuery $query, int $batch): \Generator
    {
        $name = 'preparer_cursor_' . ++$this->cursors;
        $own = !$session->inTransaction();

        if ($own) {
            $session->begin(readOnly: true);
        }

        $done = false;

        try {
            $session->run(new CompiledQuery('DECLARE ' . $name . ' NO SCROLL CURSOR FOR ' . $query->sql, $query->params));
            $fetch = new CompiledQuery(sprintf('FETCH %d FROM %s', max(1, $batch), $name), []);

            while (true) {
                $result = $session->run($fetch);
                $count = 0;
                $session->streaming = true;

                try {
                    foreach ($this->results->each($result, $query) as $row) {
                        $count++;
                        yield $row;
                    }
                } finally {
                    $session->streaming = false;
                }

                if ($count < max(1, $batch)) {
                    break;
                }
            }

            $session->statement('CLOSE ' . $name);
            $done = true;
        } finally {
            if ($own) {
                $done ? $session->commit() : $session->rollBack(); // left early: the cursor goes with the transaction
            } elseif (!$done && $session->inTransaction()) {
                try {
                    $session->statement('CLOSE ' . $name);
                } catch (\Throwable) {
                    // the transaction is failed already; it closes the cursor itself
                }
            }
        }
    }

    /** It is told by the first command inside, without commas. */
    public function characteristics(array $characteristics): array
    {
        return [null, $characteristics === [] ? null : 'SET TRANSACTION ' . implode(' ', $characteristics)];
    }
}
