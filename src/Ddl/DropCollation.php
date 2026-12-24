<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

/** DROP COLLATION, PostgreSQL only. $cascade: with the columns and indexes compared by it. */
final readonly class DropCollation implements DdlStatement
{
    public function __construct(
        public string $name,
        public bool $ifExists = false,
        public bool $cascade = false,
    ) {
    }
}
