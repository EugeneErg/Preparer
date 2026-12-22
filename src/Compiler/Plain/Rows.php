<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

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
     */
    public function __construct(public array $rows, public array $columns)
    {
    }
}
