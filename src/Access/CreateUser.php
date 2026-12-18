<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Access;

use DateTimeInterface;
use EugeneErg\Preparer\Secret;

/**
 * An account that can log in. The password is written into the statement (the database takes no
 * parameters here) and printed as '***'.
 * $validUntil — PostgreSQL only: after it the account cannot log in. MySQL's nearest, an expiring
 * password, still lets in to change it: another meaning (E15). $superuser — PostgreSQL only.
 */
final readonly class CreateUser implements AccessStatement
{
    public function __construct(
        public User $user,
        public ?Secret $password = null,
        public bool $ifNotExists = false,
        public ?int $connectionLimit = null,
        public ?DateTimeInterface $validUntil = null,
        public bool $superuser = false,
    ) {
    }
}
