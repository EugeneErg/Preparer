<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Query\Statement;

interface Compiler
{
    /** @throws PlacementException when the query is ambiguous or not expressible (docs/placement.md, §4) */
    public function compile(Statement $statement): CompiledQuery;

    /** The dialect it writes in: also how the database's answers about its schema are read. */
    public function dialect(): \EugeneErg\Preparer\Compiler\Dialect\Dialect;
}
