<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use Closure;
use EugeneErg\Preparer\Access\Grantee;
use EugeneErg\Preparer\Access\Grantees;
use EugeneErg\Preparer\Access\Privilege;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use InvalidArgumentException;

/**
 * Which rows of a table are seen and written by whom (docs/policies.md); the rest are as if they were not there:
 *
 *     new CreatePolicy('own', $orders, fn ($orders) => $orders->user_id->equals($user()))
 *     new CreatePolicy('shared', $orders, fn ($orders, $rows) => $rows->correlate($shares, $shares->order_id->equals($orders->id))->exists())
 *
 * The policies of the table are asked from now on, of everyone but its owner: RowSecurity::Forced asks the owner too.
 *
 * @template TColumns of array<string, Column<AbstractType>> = array<string, Column<AbstractType>>
 */
final readonly class CreatePolicy implements DdlStatement
{
    public ?Grantees $to;

    /**
     * @param Table<TColumns> $table
     * @param (Closure(Table<TColumns>, Rows): BooleanType)|null $using the rows that are seen, changed and deleted
     * @param (Closure(Table<TColumns>, Rows): BooleanType)|null $check what a row may become; none — the same as $using
     * @param Privilege|null $for Select, Insert, Update or Delete; null — all of them
     * @param Grantees|list<Grantee> $to no one named — everyone
     * @param bool $restrictive must hold beside the others; without it one of the others is enough
     */
    public function __construct(
        public string $name,
        public Table $table,
        public ?Closure $using = null,
        public ?Closure $check = null,
        public ?Privilege $for = null,
        Grantees|array $to = [],
        public bool $restrictive = false,
        public bool $orReplace = false,
    ) {
        $this->to = $to instanceof Grantees ? $to : ($to === [] ? null : Grantees::fromIterable($to));

        if ($for !== null && !in_array($for, [Privilege::Select, Privilege::Insert, Privilege::Update, Privilege::Delete], true)) {
            throw new InvalidArgumentException(sprintf('A policy is of rows: SELECT, INSERT, UPDATE or DELETE, not %s.', $for->value));
        }

        if ($using === null && $check === null) {
            throw new InvalidArgumentException('A policy without a condition: using:, check: or both.');
        }

        if ($for === Privilege::Insert && $using !== null) {
            throw new InvalidArgumentException('Of a row inserted only what it becomes is asked: check:, WITH CHECK.');
        }

        if ($check !== null && in_array($for, [Privilege::Select, Privilege::Delete], true)) {
            throw new InvalidArgumentException(sprintf('%s writes no rows: using: only.', $for->value));
        }
    }
}
