<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Schema\Sequence;

/** CREATE SEQUENCE [IF NOT EXISTS] (docs/sequences.md). */
final readonly class CreateSequence implements DdlStatement
{
    public function __construct(
        public Sequence $sequence,
        public bool $ifNotExists = false,
    ) {
    }
}
