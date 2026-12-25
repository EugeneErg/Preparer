<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

/**
 * ON CONFLICT (key) WHERE among DO UPDATE SET … WHERE …; without a set — DO NOTHING.
 *
 * @internal
 */
final readonly class Conflict
{
    /** @var list<string> the columns of the key; "" for an expression */
    public array $columns;

    /**
     * @param list<string|Value> $key columns and expressions
     * @param Place $place the row that is there already
     * @param array<string, Value>|null $set
     */
    public function __construct(public array $key, public Place $place, public ?array $set, public ?Value $where, public ?Value $among)
    {
        $this->columns = array_map(static fn (string|Value $k): string => is_string($k) ? $k : '', $key);
    }
}
