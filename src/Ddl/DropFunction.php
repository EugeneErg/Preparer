<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Schema\DbFunction;
use EugeneErg\Preparer\Type\AbstractType;

/** DROP FUNCTION: a described one, or by its name — PostgreSQL may have several of one name, and then asks which. */
final readonly class DropFunction implements DdlStatement
{
    /** @param DbFunction<AbstractType>|string $function */
    public function __construct(
        public DbFunction|string $function,
        public ?string $schema = null,
        public bool $ifExists = false,
    ) {
    }
}
