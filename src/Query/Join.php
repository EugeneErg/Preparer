<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Source\Source;

/** One from(): a source, how it is attached, and an optional condition. */
final readonly class Join
{
    public function __construct(
        public Source $source,
        public JoinType $type = JoinType::Inner,
        public ?Expression $on = null,
    ) {
    }
}
