<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Source\Table;

final readonly class RenameTable implements DdlStatement
{
    public function __construct(
        public Table $table,
        public string $newName,
        /** @internal as the database has it: for what is to be made anew under the new name */
        public ?Table $known = null,
    ) {
    }
}
