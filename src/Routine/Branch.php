<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Routine;

use EugeneErg\Preparer\Expression\Expression;

/** @internal IF … THEN … ELSE … END IF */
final readonly class Branch implements Step
{
    /**
     * @param list<Step> $then
     * @param list<Step> $else
     */
    public function __construct(public Expression $condition, public array $then, public array $else)
    {
    }
}
