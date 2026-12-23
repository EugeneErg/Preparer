<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Source\Table;

/**
 * An empty table made as another is: columns, defaults, keys, checks and indexes, without its foreign keys and rows.
 * PostgreSQL's CREATE TABLE new (LIKE users INCLUDING ALL), MySQL's CREATE TABLE new LIKE users.
 */
final readonly class CreateTableLike implements DdlStatement
{
    public function __construct(
        public Table $table,
        public Table $like,
        public bool $ifNotExists = false,
    ) {
    }
}
