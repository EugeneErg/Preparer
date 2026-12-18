<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

/** CREATE SCHEMA — in MySQL a schema is a database, and the statement is the same. */
final readonly class CreateSchema implements DdlStatement
{
    public function __construct(
        public string $name,
        public bool $ifNotExists = false,
    ) {
    }
}
