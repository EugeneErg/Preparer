<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;

/** A function that returns a boolean: comparisons, logic, IS NULL. */
abstract readonly class Predicate extends FunctionCall
{
    final public function sqlType(): SqlType
    {
        return SqlType::Boolean;
    }
}
