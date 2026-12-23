<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Schema\Given;
use EugeneErg\Preparer\Schema\SessionVariable;

/** A variable of the connection given a value: SET {$user} = 5, $user->set(5). */
final readonly class SetVariable implements Statement
{
    /** @internal */
    public Expression $value;

    /** @internal SessionVariable::set() */
    public function __construct(public SessionVariable $variable, mixed $value)
    {
        $this->value = Given::to(sprintf('"%s"', $variable->name), $variable->type->type, $value);
    }
}
