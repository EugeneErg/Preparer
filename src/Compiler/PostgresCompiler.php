<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use EugeneErg\Preparer\Compiler\Dialect\PostgresDialect;
use EugeneErg\Preparer\Compiler\Placement\Compilation;
use EugeneErg\Preparer\Query\Statement;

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
        return (new Compilation($this->dialect()))->compile($statement);
    }

    public function dialect(): PostgresDialect
    {
        return new PostgresDialect($this->questionMarks, $this->version);
    }
}
