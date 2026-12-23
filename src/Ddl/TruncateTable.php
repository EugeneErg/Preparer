<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Source\Table;

/**
 * TRUNCATE TABLE. MySQL always restarts AUTO_INCREMENT, so restarting is the default everywhere;
 * several tables: of one statement in PostgreSQL, one after another in MySQL;
 * keeping the counter ($restartIdentity: false) and $cascade are PostgreSQL only.
 */
final readonly class TruncateTable implements DdlStatement
{
    /** @var non-empty-list<Table> */
    public array $tables;

    /** @param Table|non-empty-list<Table> $table */
    public function __construct(
        Table|array $table,
        public bool $restartIdentity = true,
        public bool $cascade = false,
    ) {
        $this->tables = is_array($table) ? $table : [$table];
    }
}
