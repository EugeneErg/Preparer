<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Expression\Expression;

/**
 * A value in the sets it is of, NULL in $lacking ones; without a value — whether the row is of $lacking (GROUPING).
 *
 * @internal
 */
final readonly class InSets extends Value
{
    /** @param list<int> $lacking */
    public function __construct(Expression $of, public Column $set, public array $lacking, public ?Value $value)
    {
        parent::__construct($of);
    }
}
