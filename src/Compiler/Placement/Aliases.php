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

    /** A name that is there already: t3 is not given, nor those before it. */
    public function pass(string $name): void
    {
        if (preg_match('/^t(\d{1,9})$/', $name, $m) === 1) {
            $this->taken = max($this->taken, (int) $m[1]);
        }
    }

    public function taken(): int
    {
        return $this->taken;
    }
}
