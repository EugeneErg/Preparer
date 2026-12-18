<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

/** value IN (a, b, …): the first argument is the value, the rest the list. */
final readonly class In extends Predicate implements Operator
{
}
