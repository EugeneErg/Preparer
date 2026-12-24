<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Source\Table;

/**
 * UPDATE; without a set — DELETE.
 *
 * @internal
 */
final readonly class Modify
{
    /**
     * @param array<string, Value>|null $set
     * @param list<Value> $where
     * @param array<string, Value> $returning
     * @param list<Order> $orderBy which rows are the first $limit
     */
    public function __construct(
        public Table $target,
        public Place $place,
        public ?array $set,
        public array $where,
        public array $returning,
        public array $orderBy = [],
        public int|\EugeneErg\Preparer\Expression\Param|null $limit = null,
    ) {
    }
}
