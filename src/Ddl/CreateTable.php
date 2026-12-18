<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Source\Table;

/** CREATE TABLE from the table's columns and constraints. */
final readonly class CreateTable implements DdlStatement
{
    public function __construct(
        public Table $table,
        public bool $ifNotExists = false,
    ) {
    }
}
