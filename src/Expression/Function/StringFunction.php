<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;

/** Returns a string. */
abstract readonly class StringFunction extends FunctionCall
{
    final public function sqlType(): SqlType
    {
        return SqlType::String;
    }
}
