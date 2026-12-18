<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Access;

/**
 * Makes users (or roles) members of roles.
 *
 * $inherit true: the rights work at once, as in PostgreSQL. MySQL keeps a granted role off until it is
 * a default role, and setting default roles replaces the list; so the roles are added to the grantee's
 * current default roles by statements that read that list in the database — the roles someone left off
 * stay off (docs/access.md, §4). It takes the right to read mysql.default_roles.
 * $inherit false: the member switches the role on itself (SET ROLE): MySQL as it is, PostgreSQL 16+
 * WITH INHERIT FALSE.
 */
final readonly class GrantRole implements AccessStatement
{
    /**
     * @param non-empty-list<Role> $roles
     * @param non-empty-list<User|Role> $to
     */
    public function __construct(
        public array $roles,
        public array $to,
        public bool $withAdminOption = false,
        public bool $inherit = true,
    ) {
    }
}
