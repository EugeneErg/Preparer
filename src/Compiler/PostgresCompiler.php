<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use EugeneErg\Preparer\Query\SelectQuery;
use LogicException;

/**
 * PostgreSQL. Not written yet: the placement algorithm comes first,
 * test by test, from the cases of docs/placement.md.
 */
final class PostgresCompiler implements Compiler
{
    public function compile(SelectQuery $query): CompiledQuery
    {
        throw new LogicException('Not implemented yet: see docs/placement.md.');
    }
}
