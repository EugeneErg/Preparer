<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use EugeneErg\Preparer\Compiler\Dialect\PostgresDialect;
use EugeneErg\Preparer\Compiler\Placement\Compilation;
use EugeneErg\Preparer\Query\SelectQuery;

/** PostgreSQL. The rules it follows are in docs/placement.md; tests/Placement is its specification. */
final class PostgresCompiler implements Compiler
{
    public function compile(SelectQuery $query): CompiledQuery
    {
        return (new Compilation(new PostgresDialect()))->compile($query);
    }
}
