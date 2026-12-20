<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Access;

use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\View;
use EugeneErg\Preparer\Type\AbstractType;

/**
 * Rights on a table or view, on some of its columns ([$users->email, $users->name]), or on every
 * table of a schema (TablesOf).
 *
 * $withGrantOption: the grantees may give these rights on. In PostgreSQL that is per right; in MySQL
 * it covers every right they hold there, given by anyone: another meaning (E15).
 */
final readonly class Grant implements AccessStatement
{
    public Grantees $to;

    /**
     * @param non-empty-list<Privilege> $privileges
     * @param Table|View|non-empty-list<AbstractType>|TablesOf $on
     * @param Grantees|non-empty-list<Grantee> $to
     */
    public function __construct(
        public array $privileges,
        public Table|View|array|TablesOf $on,
        Grantees|array $to,
        public bool $withGrantOption = false,
    ) {
        $this->to = $to instanceof Grantees ? $to : Grantees::fromIterable($to);
    }
}
