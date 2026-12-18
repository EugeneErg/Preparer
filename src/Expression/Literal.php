<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;

/** A value supplied by the user. Compiled to a bound parameter, never inlined. */
final readonly class Literal implements Expression
{
    public SqlType $type;


    public int|float|string|bool|null $value;

    /** A date is passed as 'Y-m-d H:i:s' text, which both PostgreSQL and MySQL read as a timestamp. */
    public function __construct(int|float|string|bool|\DateTimeInterface|null $value, ?SqlType $type = null)
    {
        $this->type = $type ?? ($value === null ? SqlType::String : SqlType::ofValue($value));
        $this->value = $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value;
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
