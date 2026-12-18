<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Access;

/** PUBLIC: every role, present and future. PostgreSQL only (E15 in MySQL). */
final readonly class Everyone extends Grantee
{
    public function __construct()
    {
        parent::__construct('PUBLIC');
    }
}
