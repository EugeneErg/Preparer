<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;

/** The first argument that is not NULL. Typed by the first. */
final readonly class Coalesce extends FunctionCall
{
    public function sqlType(): SqlType
    {
        return $this->arguments->get(0)->sqlType();
    }
}
