<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Source\Table;

final readonly class RenameTable implements DdlStatement
{
    public function __construct(
        public Table $table,
        public string $newName,
    ) {
    }
}
