<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\Shape;

/**
 * Rows as one value of a list, $orders->list([…]): JSON of theirs, each a list of texts in the order of $shape->values.
 *
 * @internal
 */
final readonly class RowsList extends FunctionCall
{
    public function __construct(public Shape $shape, Expression $json)
    {
        parent::__construct($json);
    }

    public function sqlType(): SqlType
    {
        return SqlType::Json;
    }
}
