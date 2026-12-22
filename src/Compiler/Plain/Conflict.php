<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

/**
 * ON CONFLICT (columns) DO UPDATE SET … WHERE …; without a set — DO NOTHING.
 *
 * @internal
 */
final readonly class Conflict
{
    /**
     * @param list<string> $columns
     * @param Place $place the row that is there already
     * @param array<string, Value>|null $set
     */
    public function __construct(public array $columns, public Place $place, public ?array $set, public ?Value $where)
    {
    }
}
