<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Expression\Expression;

/**
 * A value where it is used. $of — what the user wrote for it: its type and kind.
 *
 * @internal
 */
abstract readonly class Value
{
    public function __construct(public Expression $of)
    {
    }
}
