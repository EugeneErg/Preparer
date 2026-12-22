<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Enum\SetOperator;
use EugeneErg\Preparer\Enum\SqlType;

/**
 * UNION, INTERSECT, EXCEPT: a part that lacks a column has NULL there.
 *
 * @internal
 */
final readonly class Union
{
    /**
     * @param list<Select> $parts
     * @param array<string, SqlType> $columns
     */
    public function __construct(public SetOperator $operator, public bool $distinct, public array $parts, public array $columns, public bool $numbered)
    {
    }
}
