<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;

/**
 * CASE WHEN c1 THEN v1 WHEN c2 THEN v2 … [ELSE e] END.
 * Arguments: c1, v1, c2, v2, …, and the ELSE value last when their number is odd. Typed by the first value, numbers by the widest.
 */
final readonly class CaseWhen extends FunctionCall
{
    public function sqlType(): SqlType
    {
        $arguments = $this->arguments->toArray();

        return Widest::of(...array_values(array_filter($arguments, static fn (int $i): bool => $i % 2 === 1 || $i === count($arguments) - 1, ARRAY_FILTER_USE_KEY)));
    }
}
