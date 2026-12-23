<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Enum\Overriding;
use EugeneErg\Preparer\Source\Table;

/** @internal */
final readonly class Insert
{
    /**
     * @param list<string> $columns
     * @param list<list<Value>>|Select $rows
     * @param array<string, Value> $returning
     */
    public function __construct(public Table $into, public array $columns, public array|Select $rows, public ?Conflict $conflict, public array $returning, public ?Overriding $overriding = null)
    {
    }
}
