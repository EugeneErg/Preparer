<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Expression\Expression;

final readonly class Order
{
    public function __construct(
        public Expression $value,
        public bool $descending = false,
    ) {
    }
}
