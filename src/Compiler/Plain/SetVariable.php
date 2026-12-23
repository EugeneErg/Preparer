<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Schema\ColumnType;

/** @internal A variable of the connection given a value. */
final readonly class SetVariable
{
    public function __construct(public string $name, public ColumnType $type, public Value $value)
    {
    }
}
