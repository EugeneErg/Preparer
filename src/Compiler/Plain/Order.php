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
    /** @param bool $lacking the value may be missing with its row, whatever it is: after an outer join, outside a grouping set */
    public function __construct(public Value $value, public bool $descending = false, public Nulls $nulls = Nulls::Last, public bool $lacking = false)
    {
    }
}
