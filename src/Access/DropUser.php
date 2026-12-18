<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Access;

/** Users and roles alike. */
final readonly class DropUser implements AccessStatement
{
    /** @param non-empty-list<User|Role> $who */
    public function __construct(public array $who, public bool $ifExists = false)
    {
    }
}
