<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;

/** A value supplied by the user. Compiled to a bound parameter, never inlined. */
final readonly class Literal implements Expression
{
    public SqlType $type;

    public function __construct(public int|float|string|bool|null $value, ?SqlType $type = null)
    {
        $this->type = $type ?? ($value === null ? SqlType::String : SqlType::ofValue($value));
    }

    public function sqlType(): SqlType
    {
        return $this->type;
    }

    public function identity(): string
    {
        return 'literal#' . $this->type->value . ':' . var_export($this->value, true);
    }
}
