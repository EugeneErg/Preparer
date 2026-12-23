<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use EugeneErg\Preparer\Expression\Expression;

/**
 * A source made of values of the query it is joined to, written before it.
 *
 * @internal
 */
interface ReadsBeside
{
    /** @return list<Expression> */
    public function reads(): array;
}
