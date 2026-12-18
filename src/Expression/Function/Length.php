<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;

/** Length in characters (MySQL: CHAR_LENGTH — its LENGTH counts bytes). */
final readonly class Length extends FunctionCall
{
    public function sqlType(): SqlType
    {
        return SqlType::Integer;
    }
}
