<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Ddl\DdlStatement;

/**
 * A database makes tables: a statement in, its text out (docs/ddl.md), as QueryWriter does with queries. What it lacks it
 * says otherwise or refuses (E15); nobody outside asks.
 *
 * @internal
 */
interface DdlWriter
{
    /** @return non-empty-list<string> one statement, or several when the database needs them */
    public function write(DdlStatement $statement): array;
}
