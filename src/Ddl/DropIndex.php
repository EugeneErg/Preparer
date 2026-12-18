<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Source\Table;

/** DROP INDEX. MySQL needs the table; $ifExists is PostgreSQL only. */
final readonly class DropIndex implements DdlStatement
{
    public function __construct(
        public string $name,
        public Table $table,
        public bool $ifExists = false,
    ) {
    }
}
