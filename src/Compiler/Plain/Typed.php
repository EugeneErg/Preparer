<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

/**
 * A bare value whose type nothing else says.
 *
 * @internal
 */
final readonly class Typed extends Value
{
    public function __construct(public Value $value)
    {
        parent::__construct($value->of);
    }
}
