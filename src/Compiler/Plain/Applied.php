<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Expression\Function\FunctionCall;

/**
 * A function or an operator.
 *
 * @internal
 */
final readonly class Applied extends Value
{
    /** @param list<Value> $arguments */
    public function __construct(public FunctionCall $call, public array $arguments)
    {
        parent::__construct($call);
    }
}
