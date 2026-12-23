<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Routine;

/** @internal out of the loop, or to its next turn */
final readonly class Leave implements Step
{
    public function __construct(public string $label, public bool $next)
    {
    }
}
