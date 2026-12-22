<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Enum\Nulls;

/**
 * A key of an ORDER BY.
 *
 * @internal
 */
final readonly class Order
{
    public function __construct(public Value $value, public bool $descending = false, public Nulls $nulls = Nulls::Last)
    {
    }
}
