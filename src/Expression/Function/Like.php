<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

/** value LIKE pattern: % any run, _ one character. Case sensitivity is the database's (PostgreSQL: yes; MySQL: by collation). */
final readonly class Like extends Predicate implements Operator
{
}
