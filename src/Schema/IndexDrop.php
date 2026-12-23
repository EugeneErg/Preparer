<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

/** The index goes: Index::drop() in AlterTable. */
final readonly class IndexDrop
{
    /** @internal */
    public function __construct(public bool $exact = false)
    {
    }

    /** The key is its name in the database. */
    public function exact(): self
    {
        return new self(true);
    }
}
