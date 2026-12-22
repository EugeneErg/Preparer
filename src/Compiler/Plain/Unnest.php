<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Source\Unnest as Source;

/**
 * UNNEST(…) WITH ORDINALITY.
 *
 * @internal
 */
final readonly class Unnest
{
    /** @param list<Value> $arrays */
    public function __construct(public Source $of, public array $arrays)
    {
    }
}
