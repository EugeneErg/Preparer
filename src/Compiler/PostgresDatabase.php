<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use EugeneErg\Preparer\Access\AccessStatement;
use EugeneErg\Preparer\Compiler\Access\PostgresAccess;
use EugeneErg\Preparer\Compiler\Ddl\PostgresDdl;
use EugeneErg\Preparer\Compiler\Dialect\PostgresSpelling;
use EugeneErg\Preparer\Compiler\Writing\PostgresWriter;
use EugeneErg\Preparer\Ddl\DdlStatement;

/**
 * PostgreSQL.
 *
 * @internal
 */
final readonly class PostgresDatabase implements Database
{
    /**
     * @param bool $questionMarks "?" instead of $1, $2…: PDO takes only "?" and numbers them itself
     * @param string $version the server's
     */
    public function __construct(private bool $questionMarks, private string $version)
    {
    }

    public function write(Plain\Statement|DdlStatement|AccessStatement $statement): CompiledQuery
    {
        $spelling = new PostgresSpelling($this->version);
        // a writer of one query keeps its parameters: a new one each time
        $queries = fn (bool $inline): PostgresWriter => new PostgresWriter($spelling, $inline, $this->questionMarks);

        return match (true) {
            $statement instanceof Plain\Statement => $queries(false)->write($statement),
            $statement instanceof DdlStatement => (new PostgresDdl($spelling, static fn (): PostgresWriter => $queries(true)))->write($statement),
            $statement instanceof AccessStatement => (new PostgresAccess($spelling))->write($statement),
        };
    }
}
