<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Schema\DbFunction;
use EugeneErg\Preparer\Type\AbstractType;

/** CREATE [OR REPLACE] FUNCTION of a function described with its body (docs/routines.md). */
final readonly class CreateFunction implements DdlStatement
{
    /** @param DbFunction<AbstractType> $function */
    public function __construct(
        public DbFunction $function,
        public bool $orReplace = false,
    ) {
    }
}
