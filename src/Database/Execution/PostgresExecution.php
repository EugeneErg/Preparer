<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Database\Execution;

use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Dialect\SchemaReading;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Database\Session;
use EugeneErg\Preparer\Plan\Result;
use EugeneErg\Preparer\Value\Types;
use PDO;

/** @internal */
final class PostgresExecution extends StandardExecution
{
    private int $cursors = 0;

    /** Of the version the server names. */
    public static function compiler(PDO $pdo): PostgresCompiler
    {
        $version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);

        return new PostgresCompiler(
            questionMarks: true,
            version: is_string($version) && preg_match('/^\d+(\.\d+)?/', $version, $m) === 1 ? $m[0] : '16.0',
        );
    }

    /** By a server cursor, $batch rows at a time, inside a transaction: the one open, or its own. */
    public function stream(Session $session, CompiledQuery $query, SchemaReading $reading, int $batch): \Generator
    {
        $name = 'preparer_cursor_' . ++$this->cursors;
        $own = !$session->inTransaction();

        if ($own) {
            $session->begin(readOnly: true);
        }

        $done = false;

        try {
            $session->send(new CompiledQuery('DECLARE ' . $name . ' NO SCROLL CURSOR FOR ' . $query->sql, $query->params));
            $fetch = new CompiledQuery(sprintf('FETCH %d FROM %s', max(1, $batch), $name), []);

            while (true) {
                $answer = $session->send($fetch);
                $types ??= Result::types($answer->columns(), $query->columns, $reading);
                $count = 0;
                $session->streaming = true;

                try {
                    foreach ($answer->each() as $row) {
                        $count++;
                        yield Types::row($row, $types);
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
