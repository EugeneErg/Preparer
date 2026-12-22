<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;

/** (a, b): the left side of (a, b) IN (SELECT x, y …). Made by Type\Row, not a value by itself. */
final readonly class RowValue extends FunctionCall
{
    public function sqlType(): SqlType
    {
        return SqlType::Unknown;
    }
}
