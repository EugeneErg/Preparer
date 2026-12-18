<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Query\SelectQuery;

/**
 * ANY (SELECT one column …) / ALL (…): the right side of a comparison — x > ALL (…) holds when x is
 * greater than every value. Like EXISTS, the query lives inside the expression.
 */
final readonly class Quantified implements Expression
{
    public function __construct(public SelectQuery $query, public bool $all)
    {
    }

    public function sqlType(): SqlType
    {
        $select = $this->query->getSelect();

        return count($select) === 1 ? array_values($select)[0]->expression->sqlType() : SqlType::Unknown;
    }

    public function identity(): string
    {
        return ($this->all ? 'all#' : 'any#') . spl_object_id($this->query);
    }
}
