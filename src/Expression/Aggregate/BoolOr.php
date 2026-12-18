<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Aggregate;

use EugeneErg\Preparer\Enum\SqlType;

/** TRUE when the condition holds in some row (NULLs skipped); NULL over no rows. */
final readonly class BoolOr extends Aggregate
{
    public function sqlType(): SqlType
    {
        return SqlType::Boolean;
    }
}
