<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Expression\WindowFunction;

/**
 * A window function of the query it stands in.
 *
 * @internal
 */
final readonly class Windowed extends Value
{
    /**
     * @param list<Value> $arguments
     * @param list<Value> $partition
     * @param list<Order> $order
     */
    public function __construct(public WindowFunction $function, public array $arguments, public ?Value $default, public array $partition, public array $order, public ?Value $filter = null)
    {
        parent::__construct($function);
    }
}
