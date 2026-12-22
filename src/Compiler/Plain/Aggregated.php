<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Expression\Aggregate\Aggregate;

/**
 * An aggregate over the rows of the query it stands in.
 *
 * @internal
 */
final readonly class Aggregated extends Value
{
    /** @param list<Order> $order */
    public function __construct(public Aggregate $aggregate, public ?Value $value, public ?Value $filter, public array $order)
    {
        parent::__construct($aggregate);
    }
}
