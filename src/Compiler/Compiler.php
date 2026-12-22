<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use EugeneErg\Preparer\Compiler\Dialect\SchemaReading;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Query\Statement;

interface Compiler
{
    /** @throws PlacementException when the query is ambiguous or not expressible (docs/placement.md, §4) */
    public function compile(Statement $statement): CompiledQuery;

    /** How the database's answers about its schema are asked for and read. */
    public function schema(): SchemaReading;
}
