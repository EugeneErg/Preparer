<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Source\Table;

/** DROP TRIGGER: by the name it was made with, and its table. */
final readonly class DropTrigger implements DdlStatement
{
    public function __construct(public string $name, public Table $table, public bool $ifExists = false)
    {
    }
}
