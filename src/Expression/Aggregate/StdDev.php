<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Aggregate;

use EugeneErg\Preparer\Enum\SqlType;

/** Sample standard deviation; NULL over fewer than two rows. */
final readonly class StdDev extends Aggregate
{
    public function sqlType(): SqlType
    {
        return SqlType::Float;
    }
}
