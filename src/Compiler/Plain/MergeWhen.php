<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Enum\Overriding;
use EugeneErg\Preparer\Query\MergeCase;

/** @internal */
final readonly class MergeWhen
{
    /** @param array<string, Value>|null $set of UPDATE or INSERT; null — DELETE */
    public function __construct(public MergeCase $case, public ?Value $when, public ?array $set, public bool $nothing, public ?Overriding $overriding = null)
    {
    }
}
