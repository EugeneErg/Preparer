<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

/** Lets an object be written into the string syntax by interpolation: "{$users}.name". */
trait Embeddable
{
    public function __toString(): string
    {
        return Registry::token($this);
    }
}
