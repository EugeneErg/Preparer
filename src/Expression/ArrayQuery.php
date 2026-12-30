<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Source\Rows;

/**
 * ARRAY(SELECT x … ORDER BY …) of the standard: the values of a query's rows, in its order; an empty array
 * when there are none. $query selects one value, the ARRAY_AGG over the query asked for; like EXISTS, it
 * lives inside the expression and may refer to the query that uses it.
 */
final readonly class ArrayQuery implements OfQuery
{
    public function __construct(public Rows $query, public ArrayOf $of)
    {
    }

    public function query(): Rows
    {
        return $this->query;
    }

    public function sqlType(): SqlType
    {
        return SqlType::Array;
    }

    public function identity(): string
    {
        return 'arrayquery#' . spl_object_id($this->query);
    }
}
