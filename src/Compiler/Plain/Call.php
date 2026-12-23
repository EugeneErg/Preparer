<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Schema\DbProcedure;

/** @internal CALL of a procedure: the values given to it, by the names of its parameters. */
final readonly class Call
{
    /** @param array<string, Value> $values */
    public function __construct(public DbProcedure $procedure, public array $values)
    {
    }
}
