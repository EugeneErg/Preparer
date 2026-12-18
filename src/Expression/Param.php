<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;

/** A named value given later: CompiledQuery::bind(['name' => …]) — like Assert::ref() in eugene-erg/assert. */
final readonly class Param implements Expression
{
    public function __construct(public string $name, public SqlType $type = SqlType::Unknown)
    {
    }

    public function sqlType(): SqlType
    {
        return $this->type;
    }

    public function identity(): string
    {
        return 'param#' . $this->name;
    }
}
