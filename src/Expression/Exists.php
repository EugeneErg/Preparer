<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Source\Rows;

/**
 * EXISTS (subquery). The subquery is not in any from(): it lives inside the expression and may refer
 * to the query that uses it.
 */
final readonly class Exists implements OfQuery
{
    public function __construct(public Rows $query)
    {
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
        return 'exists#' . spl_object_id($this->query);
    }
}
