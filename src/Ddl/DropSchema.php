<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

/**
 * DROP SCHEMA. MySQL drops a database with everything in it, which is PostgreSQL's CASCADE:
 * so in MySQL $cascade must be true — a refusing drop of a non-empty schema cannot be had there.
 */
final readonly class DropSchema implements DdlStatement
{
    public function __construct(
        public string $name,
        public bool $ifExists = false,
        public bool $cascade = false,
    ) {
    }
}
