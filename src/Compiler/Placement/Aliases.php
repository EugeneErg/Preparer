<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

/**
 * t1, t2…: one count for the whole statement.
 *
 * @internal
 */
final class Aliases
{
    private int $taken = 0;

    public function next(): string
    {
        return 't' . ++$this->taken;
    }

    public function taken(): int
    {
        return $this->taken;
    }
}
