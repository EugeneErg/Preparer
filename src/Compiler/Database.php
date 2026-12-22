<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use EugeneErg\Preparer\Access\AccessStatement;
use EugeneErg\Preparer\Ddl\DdlStatement;

/**
 * A database: a statement in, its text and parameters out — a query, a table, a right. What it has of its own, what it
 * lacks and how that is said otherwise is inside; nobody outside asks (docs/placement.md, §5a).
 *
 * @internal
 */
interface Database
{
    public function write(Plain\Statement|DdlStatement|AccessStatement $statement): CompiledQuery;
}
