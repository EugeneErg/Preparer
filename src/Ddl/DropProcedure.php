<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Schema\DbProcedure;

/** DROP PROCEDURE: a described one, or by its name — PostgreSQL may have several of one name, and then asks which. */
final readonly class DropProcedure implements DdlStatement
{
    public function __construct(
        public DbProcedure|string $procedure,
        public ?string $schema = null,
        public bool $ifExists = false,
    ) {
    }
}
