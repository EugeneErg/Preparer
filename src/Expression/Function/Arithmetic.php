<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;

/** An interval if one argument is (months, microseconds: numbers in queries); integer if every argument is, numeric otherwise. */
abstract readonly class Arithmetic extends FunctionCall
{
    public function sqlType(): SqlType
    {
        $types = $this->arguments->map(static fn ($a): SqlType => $a->sqlType())->toArray();

        return match (true) {
            in_array(SqlType::Interval, $types, true) => SqlType::Interval,
            in_array(SqlType::Duration, $types, true) => SqlType::Duration,
            in_array(SqlType::Months, $types, true) => SqlType::Months,
            in_array(SqlType::Float, $types, true) => SqlType::Float,
            array_filter($types, static fn (SqlType $t): bool => $t !== SqlType::Integer) === [] => SqlType::Integer,
            default => SqlType::Numeric,
        };
    }
}
