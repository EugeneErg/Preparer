<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Writing;

use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Plain;

/**
 * A database: our objects in, its text out (docs/placement.md, §5a). What it has of its own, what it lacks and how that is
 * said otherwise, nobody outside asks.
 *
 * @internal
 */
interface QueryWriter
{
    public function write(Plain\Statement $statement): CompiledQuery;
}
