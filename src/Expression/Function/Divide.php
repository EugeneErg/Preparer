<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;

/** Always numeric: integer division is a separate function, not a silent truncation. */
final readonly class Divide extends Arithmetic implements Operator
{
    public function sqlType(): SqlType
    {
        return SqlType::Numeric;
    }
}
