<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;

/** Integer if every argument is integer, numeric otherwise. */
abstract readonly class Arithmetic extends FunctionCall
{
    public function sqlType(): SqlType
    {
        $types = $this->arguments->map(static fn ($a): SqlType => $a->sqlType())->toArray();

        return match (true) {
            in_array(SqlType::Float, $types, true) => SqlType::Float,
            array_filter($types, static fn (SqlType $t): bool => $t !== SqlType::Integer) === [] => SqlType::Integer,
            default => SqlType::Numeric,
        };
    }
}
