<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Access;

/** A new name for a user or role; in MySQL the host stays. */
final readonly class RenameUser implements AccessStatement
{
    public function __construct(public User|Role $who, public string $newName)
    {
    }
}
