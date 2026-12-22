<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Expression\Expression;

/**
 * A query in an expression.
 *
 * @internal
 */
final readonly class Nested extends Value
{
    /** @param Value|null $value of IN */
    public function __construct(Expression $of, public Select $select, public ?Value $value = null)
    {
        parent::__construct($of);
    }
}
