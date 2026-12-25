<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Source\Table;

/**
 * DROP TABLE. $cascade drops what depends on the tables too (views, foreign keys) — PostgreSQL only:
 * MySQL accepts the word and ignores it, so there it is refused rather than meaning something else.
 * $temporary drops temporary ones alone, never a table of that name that all see; in MySQL also inside a transaction.
 */
final readonly class DropTable implements DdlStatement
{
    /** @param non-empty-list<Table> $tables */
    public function __construct(
        public array $tables,
        public bool $ifExists = false,
        public bool $cascade = false,
        public bool $temporary = false,
    ) {
    }
}
