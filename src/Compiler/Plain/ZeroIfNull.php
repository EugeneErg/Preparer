<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

/**
 * A count of rows of which there may be none: 0, not NULL.
 *
 * @internal
 */
final readonly class ZeroIfNull extends Value
{
    public function __construct(public Value $value)
    {
        parent::__construct($value->of);
    }
}
