<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Routine;

use EugeneErg\Preparer\Expression\Expression;

/** @internal WHILE … DO … END WHILE */
final readonly class WhileLoop implements Step
{
    /** @param list<Step> $steps */
    public function __construct(public string $label, public Expression $condition, public array $steps)
    {
    }
}
