<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\View;

/**
 * A source and what joins it; the first of a FROM has no condition.
 *
 * @internal
 */
final readonly class Join
{
    /** @param list<Value> $on */
    public function __construct(
        public Place $place,
        public Table|View|Select|Union|With|Rows|Unnest|Series|Numbers $source,
        public JoinType $type = JoinType::Inner,
        public bool $lateral = false,
        public array $on = [],
    ) {
    }
}
