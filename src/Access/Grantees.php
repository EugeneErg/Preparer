<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Access;

use EugeneErg\Collections\ImmutableList;
use InvalidArgumentException;

/**
 * Who a GRANT gives to or a REVOKE takes from: never no one, so a statement without grantees fails
 * when it is made, not when it is compiled.
 *
 * @extends ImmutableList<Grantee>
 */
final readonly class Grantees extends ImmutableList
{
    protected const TYPE = Grantee::class;

    protected function assertInvariants(): void
    {
        if ($this->isEmpty()) {
            throw new InvalidArgumentException('No one to give to or take from.');
        }
    }
}
