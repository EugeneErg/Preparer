<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Source\Table;

/**
 * TRUNCATE TABLE. MySQL always restarts AUTO_INCREMENT, so restarting is the default everywhere;
 * keeping the counter ($restartIdentity: false) and $cascade are PostgreSQL only.
 */
final readonly class TruncateTable implements DdlStatement
{
    public function __construct(
        public Table $table,
        public bool $restartIdentity = true,
        public bool $cascade = false,
    ) {
    }
}
