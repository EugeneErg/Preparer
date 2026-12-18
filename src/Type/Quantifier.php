<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Expression\Quantified;

/**
 * ALL (query) or ANY (query): stands on the right of a comparison, $t->price->less(Sql::all($q)).
 * Not a value of its own, so it has no methods: it is compared with, never computed.
 */
final readonly class Quantifier
{
    public function __construct(public Quantified $expression)
    {
    }
}
