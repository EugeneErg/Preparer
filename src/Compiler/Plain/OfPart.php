<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Expression\Expression;

/**
 * A value of one part of a union: NULL in the rows of others, where $key is not $part.
 *
 * @internal
 */
final readonly class OfPart extends Value
{
    public function __construct(Expression $of, public Column $column, public Column $key, public int $part)
    {
        parent::__construct($of);
    }
}
