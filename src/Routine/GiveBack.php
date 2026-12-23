<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Routine;

use EugeneErg\Preparer\Expression\Expression;

/** @internal RETURN … */
final readonly class GiveBack implements Step
{
    public function __construct(public Expression $value)
    {
    }
}
