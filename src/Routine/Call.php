<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Routine;

use EugeneErg\Preparer\Expression\Argument;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Schema\DbProcedure;

/** @internal CALL inside a routine: for each parameter a value, or a variable of its type, that takes what is given back. */
final readonly class Call implements Step
{
    /**
     * @param array<string, Expression> $values
     * @param array<string, Argument> $variables
     */
    public function __construct(public DbProcedure $procedure, public array $values, public array $variables)
    {
    }
}
