<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Aggregate;

use EugeneErg\Preparer\Enum\SqlType;

/** COUNT(*) without a value, COUNT(value) / COUNT(DISTINCT value) with one. 0 over an empty set. */
final readonly class Count extends Aggregate
{
    public function sqlType(): SqlType
    {
        return SqlType::Integer;
    }
}
