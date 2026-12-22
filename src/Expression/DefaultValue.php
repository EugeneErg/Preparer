<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;

/** DEFAULT: what the column has by itself. Alone in set() of INSERT or UPDATE; made by Sql::default(). */
final readonly class DefaultValue implements Expression
{
    public function sqlType(): SqlType
    {
        return SqlType::Unknown;
    }

    public function identity(): string
    {
        return 'default';
    }
}
