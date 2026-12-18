<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;

/**
 * CREATE [UNIQUE] INDEX on columns or expressions of the table: [$users->email], [$users->email->lower()].
 * $ifNotExists is PostgreSQL only.
 */
final readonly class CreateIndex implements DdlStatement
{
    /** @param non-empty-list<AbstractType> $parts */
    public function __construct(
        public string $name,
        public Table $table,
        public array $parts,
        public bool $unique = false,
        public bool $ifNotExists = false,
    ) {
    }
}
