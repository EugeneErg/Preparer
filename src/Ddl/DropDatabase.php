<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

/** DROP DATABASE, with all that is in it. */
final readonly class DropDatabase implements DdlStatement
{
    public function __construct(
        public string $name,
        public bool $ifExists = false,
    ) {
    }
}
