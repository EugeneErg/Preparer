<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Query\SelectQuery;
use LogicException;

/**
 * (SELECT x …): the one value of a query of one row, NULL when it has none; more rows are the database's error.
 * Like EXISTS, the query lives inside the expression and may refer to the query that uses it.
 */
final readonly class ValueQuery implements Expression
{
    /** What the query selects: it says the type. */
    public Expression $value;

    public function __construct(public SelectQuery $query)
    {
        $select = array_values($query->getSelect());

        if (count($select) !== 1) {
            throw new LogicException(sprintf('A query is a value when it selects one column, not %d.', count($select)));
        }

        $this->value = $select[0]->expression;
    }

    public function sqlType(): SqlType
    {
        return $this->value->sqlType();
    }

    public function identity(): string
    {
        return 'valuequery#' . spl_object_id($this->query);
    }
}
