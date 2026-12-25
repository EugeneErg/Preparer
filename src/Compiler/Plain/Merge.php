<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Source\Table;

/** @internal */
final readonly class Merge
{
    /**
     * @param Join $using the source and what pairs its rows
     * @param list<MergeWhen> $clauses
     * @param array<string, Value> $returning
     */
    public function __construct(public Table $into, public Place $place, public Join $using, public array $clauses, public array $returning = [])
    {
    }
}
