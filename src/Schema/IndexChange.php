<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

/** What AlterTable does with an index that is there: another one under its name, or another name. Made by Index. */
final readonly class IndexChange
{
    /** @internal */
    public function __construct(public ?Index $index = null, public ?string $newName = null)
    {
    }
}
