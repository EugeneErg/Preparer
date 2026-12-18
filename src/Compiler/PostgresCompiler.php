<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use EugeneErg\Preparer\Compiler\Postgres\Compilation;
use EugeneErg\Preparer\Query\SelectQuery;

/** PostgreSQL. The rules it follows are in docs/placement.md; tests/Placement is its specification. */
final class PostgresCompiler implements Compiler
{
    public function compile(SelectQuery $query): CompiledQuery
    {
        return (new Compilation())->compile($query);
    }
}
