<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use EugeneErg\Preparer\Compiler\Dialect\PostgresDialect;
use EugeneErg\Preparer\Compiler\Placement\Compilation;
use EugeneErg\Preparer\Query\Statement;

/** PostgreSQL. The rules it follows are in docs/placement.md; tests/Placement is its specification. */
final class PostgresCompiler implements Compiler
{
    public function compile(Statement $statement): CompiledQuery
    {
        return (new Compilation(new PostgresDialect()))->compile($statement);
    }
}
