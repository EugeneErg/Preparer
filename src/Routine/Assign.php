<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Routine;

use EugeneErg\Preparer\Expression\Argument;
use EugeneErg\Preparer\Expression\Expression;

/** @internal SET r = r * n */
final readonly class Assign implements Step
{
    public function __construct(public Argument $variable, public Expression $value)
    {
    }
}
