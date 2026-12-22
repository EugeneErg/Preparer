<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Expression\Expression;

/**
 * VALUES (…), (…).
 *
 * @internal
 */
final readonly class Rows
{
    /**
     * @param list<list<Value>> $rows
     * @param list<string> $columns
     * @param list<Expression|null> $typical a cell of each column that says its type
     */
    public function __construct(public array $rows, public array $columns, public array $typical)
    {
    }
}
