<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

/**
 * 1, 2, … $count.
 *
 * @internal
 */
final readonly class Numbers
{
    public function __construct(public int $count)
    {
    }
}
