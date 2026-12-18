<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Access;

/** An account that can log in: CREATE ROLE … LOGIN in PostgreSQL, CREATE USER in MySQL. */
final readonly class User extends Grantee
{
}
