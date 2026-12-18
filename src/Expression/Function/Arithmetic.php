<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;

/** Integer if every argument is integer, numeric otherwise. */
abstract readonly class Arithmetic extends FunctionCall
{
    public function sqlType(): SqlType
    {
        return $this->arguments->all(static fn ($a): bool => $a->sqlType() === SqlType::Integer)
            ? SqlType::Integer
            : SqlType::Numeric;
    }
}
