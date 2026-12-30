<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Source\Rows;

/** A value a query of its own is inside of: EXISTS (…). The query may refer to the one that uses the value. */
interface OfQuery extends Expression
{
    public function query(): Rows;
}
