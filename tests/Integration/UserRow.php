<?php

declare(strict_types=1);

namespace Tests\Integration;

final readonly class UserRow
{
    public function __construct(public int $id, public string $name)
    {
    }
}
