<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

/** @internal */
final readonly class MergeWhen
{
    /** @param array<string, Value>|null $set of UPDATE or INSERT; null — DELETE */
    public function __construct(public bool $matched, public ?Value $when, public ?array $set, public bool $nothing)
    {
    }
}
