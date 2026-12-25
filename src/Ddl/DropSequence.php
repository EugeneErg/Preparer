<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Schema\Sequence;

/** DROP SEQUENCE [IF EXISTS] … [CASCADE]: with the defaults of columns that take their numbers from it. */
final readonly class DropSequence implements DdlStatement
{
    public function __construct(
        public Sequence $sequence,
        public bool $ifExists = false,
        public bool $cascade = false,
    ) {
    }
}
