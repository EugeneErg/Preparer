<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use EugeneErg\Preparer\Query\Unlisten;
use EugeneErg\Preparer\Query\Listen;
use EugeneErg\Preparer\Compiler\Dialect\PostgresReading;
use EugeneErg\Preparer\Compiler\Dialect\PostgresSpelling;
use EugeneErg\Preparer\Compiler\Planning\PostgresPlanner;
use EugeneErg\Preparer\Plan\Plan;
use EugeneErg\Preparer\Query\Explain;
use EugeneErg\Preparer\Query\LockTable;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Source\Table;

/** PostgreSQL. The rules it follows are in docs/placement.md; tests/Placement is its specification. */
final class PostgresCompiler implements Compiler
{
    /**
     * @param bool $questionMarks "?" placeholders, as PDO expects; $1, $2… by default
     * @param string $version the server's (Connection passes it); what came later is refused on older ones
     */
    public function __construct(private readonly bool $questionMarks = false, private readonly string $version = '16.0')
    {
    }

    public function compile(Statement $statement): CompiledQuery
    {
        if ($statement instanceof Explain) {
            // BUFFERS: what has been read, from memory and from disk; with ANALYZE it is there by itself from version 18
            return $this->compile($statement->query)->after($statement->analyze ? 'EXPLAIN (ANALYZE, BUFFERS) ' : 'EXPLAIN ');
        }

        if ($statement instanceof LockTable) {
            return new CompiledQuery('LOCK TABLE ' . implode(', ', array_map(fn (Table $t): string => $this->schema()->name($t->getName(), $t->getSchema()), $statement->tables))
                . ' IN ' . $statement->mode->value . ' MODE' . ($statement->noWait ? ' NOWAIT' : ''));
        }

        if ($statement instanceof Listen) {
            return new CompiledQuery('LISTEN ' . $this->schema()->name($statement->channel, null));
        }

        if ($statement instanceof Unlisten) {
            return new CompiledQuery('UNLISTEN ' . ($statement->channel === null ? '*' : $this->schema()->name($statement->channel, null)));
        }

        return Compilation::compile($statement, new PostgresDatabase($this->questionMarks, $this->version));
    }

    public function plan(Statement|CompiledQuery $statement): Plan
    {
        return (new PostgresPlanner($this, $this->schema()))->plan($statement);
    }

    public function schema(): PostgresReading
    {
        return new PostgresReading(new PostgresSpelling($this->version), $this->questionMarks);
    }
}
