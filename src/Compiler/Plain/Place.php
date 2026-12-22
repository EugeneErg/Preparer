<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Source\Table;

/**
 * A source as its columns are read: by an alias, by the name of the table, or — neither — with nothing before them.
 *
 * @internal
 */
final readonly class Place
{
    public function __construct(public ?string $alias = null, public ?Table $table = null)
    {
    }
}
