<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;

/** The current date and time of the database. */
final readonly class Now extends FunctionCall
{
    public function sqlType(): SqlType
    {
        return SqlType::DateTime;
    }
}
