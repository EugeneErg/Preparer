<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

/**
 * SET CONSTRAINTS ALL DEFERRED: to the end of the transaction, the keys that may wait are checked at COMMIT; IMMEDIATE — now and
 * after each statement. PostgreSQL's (docs/ddl.md).
 */
final readonly class SetConstraints implements DdlStatement
{
    /** @param list<string> $names of the constraints; none — all that may wait */
    public function __construct(
        public bool $deferred,
        public array $names = [],
        public ?string $schema = null,
    ) {
    }
}
