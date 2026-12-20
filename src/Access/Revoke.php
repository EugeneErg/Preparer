<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Access;

use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\View;
use EugeneErg\Preparer\Type\AbstractType;

/**
 * Takes rights back. $grantOptionOnly: only the right to give them on (PostgreSQL; in MySQL that option
 * is not per right — E15). $cascade: also from whom the grantees gave them (PostgreSQL only).
 * $ifGranted: no error when a grantee does not have the right — PostgreSQL only warns anyway; MySQL
 * fails without it, and takes it from 8.0.30.
 */
final readonly class Revoke implements AccessStatement
{
    public Grantees $from;

    /**
     * @param non-empty-list<Privilege> $privileges
     * @param Table|View|non-empty-list<AbstractType>|TablesOf $on
     * @param Grantees|non-empty-list<Grantee> $from
     */
    public function __construct(
        public array $privileges,
        public Table|View|array|TablesOf $on,
        Grantees|array $from,
        public bool $grantOptionOnly = false,
        public bool $cascade = false,
        public bool $ifGranted = false,
    ) {
        $this->from = $from instanceof Grantees ? $from : Grantees::fromIterable($from);
    }
}
