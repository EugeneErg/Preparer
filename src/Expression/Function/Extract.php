<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\DatePart;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;

/** EXTRACT(part FROM value) as an integer in every dialect. */
final readonly class Extract extends FunctionCall
{
    public function __construct(public DatePart $part, Expression $value)
    {
        parent::__construct($value);
    }

    public function sqlType(): SqlType
    {
        return SqlType::Integer;
    }

    public function identity(): string
    {
        return parent::identity() . ':' . $this->part->value;
    }
}
