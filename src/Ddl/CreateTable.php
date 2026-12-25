<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Enum\OnCommit;
use EugeneErg\Preparer\Source\Table;
use InvalidArgumentException;

/**
 * CREATE TABLE from the table's columns and constraints. $temporary: seen by this connection alone, gone with it (docs/ddl.md).
 */
final readonly class CreateTable implements DdlStatement
{
    public function __construct(
        public Table $table,
        public bool $ifNotExists = false,
        public bool $temporary = false,
        public ?OnCommit $onCommit = null,
    ) {
        if ($onCommit !== null && !$temporary) {
            throw new InvalidArgumentException('ON COMMIT is of a temporary table: temporary: true.');
        }
    }
}
