<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Access;

/**
 * Takes roles back; MySQL also drops them from the default roles by itself.
 * $adminOptionOnly: only the right to give the role on — PostgreSQL only (E15 in MySQL).
 */
final readonly class RevokeRole implements AccessStatement
{
    /**
     * @param non-empty-list<Role> $roles
     * @param non-empty-list<User|Role> $from
     */
    public function __construct(public array $roles, public array $from, public bool $adminOptionOnly = false)
    {
    }
}
