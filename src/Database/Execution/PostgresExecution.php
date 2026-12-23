<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Database\Execution;

use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Compiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Database\Session;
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
