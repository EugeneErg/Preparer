<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Enum\Nulls;
use EugeneErg\Preparer\Expression\Expression;

/** A sort key: descending or not, and where NULLs go — unsaid, NULL is greater than any value (PostgreSQL's). */
final readonly class Order
{
    public function __construct(
        public Expression $value,
        public bool $descending = false,
        public ?Nulls $nulls = null,
    ) {
    }

    /** Where NULLs go: as said, or last ascending and first descending. */
    public function nulls(): Nulls
    {
        return $this->nulls ?? ($this->descending ? Nulls::First : Nulls::Last);
    }

    public function identity(): string
    {
        return $this->value->identity() . ($this->descending ? ' desc' : '') . ($this->nulls === null ? '' : ' nulls ' . $this->nulls->value);
    }
}
