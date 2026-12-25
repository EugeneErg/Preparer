<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Schema\Sequence;

/** ALTER SEQUENCE … RESTART: from its first number again, or WITH another one, this once. */
final readonly class RestartSequence implements DdlStatement
{
    public function __construct(
        public Sequence $sequence,
        public ?int $with = null,
    ) {
    }
}
