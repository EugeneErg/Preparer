<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

/**
 * DDL of one database, as that database wrote it: what reading the schema found and the objects do not
 * hold (a GIN or FULLTEXT index, a prefix index, a view the syntax does not take). Written as it is for
 * the same database; refused (E15) for another.
 */
final readonly class RawDdl implements DdlStatement
{
    public function __construct(public string $sql, public string $family)
    {
    }
}
