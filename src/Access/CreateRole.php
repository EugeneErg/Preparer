<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Access;

final readonly class CreateRole implements AccessStatement
{
    public function __construct(public Role $role, public bool $ifNotExists = false)
    {
    }
}
