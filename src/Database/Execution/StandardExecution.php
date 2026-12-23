<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Database\Execution;

use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Dialect\SchemaReading;
use EugeneErg\Preparer\Database\PdoAnswer;
use EugeneErg\Preparer\Database\Session;
use EugeneErg\Preparer\Plan\Result;
use EugeneErg\Preparer\Value\Types;
use PDOException;

/**
 * What of sending is the database's own: cursors, isolation, several statements at once. What to send is said by plans
 * (Plan\Plan). A database that differs has a class of its own over this one (docs/placement.md, §5a).
 *
 * @internal
 */
class StandardExecution
{
    /**
     * The rows of a SELECT one by one, not all in memory at once.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function stream(Session $session, CompiledQuery $query, SchemaReading $reading, int $batch): \Generator
    {
        yield from $this->streamed($session, $session->send($query), $query, $reading);
    }

    /** @return \Generator<int, array<string, mixed>> */
    protected function streamed(Session $session, PdoAnswer $answer, CompiledQuery $query, SchemaReading $reading): \Generator
    {
        $session->streaming = true;

        try {
            $types = Result::types($answer->columns(), $query->columns, $reading);

            foreach ($answer->each() as $row) {
                yield Types::row($row, $types);
            }
        } finally {
            $answer->close();
            $session->streaming = false;
        }
    }

    /**
     * Several statements of one step, sent as one where the database takes it so.
     *
     * @param non-empty-list<string> $statements
     */
    public function together(\PDO $pdo, array $statements): void
    {
        foreach ($statements as $sql) {
            $pdo->exec($sql);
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

    /** Whether after this failure the whole transaction is gone, not the statement or the last savepoint only. */
    public function endsTransaction(PDOException $failure): bool
    {
        return false;
    }
}
