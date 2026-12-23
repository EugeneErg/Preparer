<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Schema\DbProcedure;

/** CREATE [OR REPLACE] PROCEDURE of a procedure described with its body (docs/routines.md). */
final readonly class CreateProcedure implements DdlStatement
{
    public function __construct(
        public DbProcedure $procedure,
        public bool $orReplace = false,
    ) {
    }
}
