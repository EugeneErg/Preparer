<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Access;

/**
 * Who receives rights: a user (can log in), a role (cannot), or Everyone.
 *
 * The host is MySQL's: 'name'@'host' is an account there, and null is '%' — any host, the same account
 * MySQL creates when the host is left out. PostgreSQL has no host in SQL (addresses are limited in
 * pg_hba.conf): a host other than '%' is refused there (E15). Accounts with the same name and other
 * hosts are other accounts, as in MySQL; they are never guessed or touched (docs/access.md).
 */
abstract readonly class Grantee
{
    public ?string $host;

    public function __construct(public string $name, ?string $host = null)
    {
        $this->host = $host === '%' ? null : $host;
    }
}
