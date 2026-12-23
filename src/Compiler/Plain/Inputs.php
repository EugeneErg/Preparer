<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

/** @internal Values put, before a CALL, into the variables it takes them from and gives them back in. */
final readonly class Inputs
{
    /** @param non-empty-array<string, Value> $values */
    public function __construct(public array $values)
    {
    }
}
