<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Function\Operator;
use EugeneErg\Preparer\Source\Rows;

/** value IN (SELECT one column …). Like EXISTS, the query lives inside the expression. */
final readonly class InQuery implements Composed, OfQuery, Operator
{
    public function __construct(public Expression $value, public Rows $query)
    {
    }

    public function parts(): array
    {
        return [$this->value];
    }

    public function query(): Rows
    {
        return $this->query;
    }

    public function sqlType(): SqlType
    {
        return SqlType::Boolean;
    }

    public function identity(): string
    {
        return 'in#' . $this->value->identity() . '#' . spl_object_id($this->query);
    }
}
