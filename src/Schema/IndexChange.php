<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

/** What AlterTable does with an index that is there: another one under its name, or another name. Made by Index. */
final readonly class IndexChange
{
    /**
     * @internal
     * @param bool $exact the key is the name in the database
     * @param bool $exactNew so is the new one
     */
    public function __construct(public ?Index $index = null, public ?string $newName = null, public bool $exact = false, public bool $exactNew = false)
    {
    }

    /** The key, the name it has now, is its name in the database. */
    public function exact(): self
    {
        return new self($this->index, $this->newName, true, $this->exactNew);
    }
}
