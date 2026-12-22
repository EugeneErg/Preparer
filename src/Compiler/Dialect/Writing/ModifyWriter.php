<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect\Writing;

use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;

/**
 * How a dialect writes INSERT, UPDATE and DELETE, as SelectWriter does SELECT.
 *
 * @internal
 */
interface ModifyWriter
{
    /** INSERT INTO … and its rows, WITH (or "") where the dialect wants it. */
    public function insert(string $into, string $with, string $rows): string;

    /**
     * Assignments in an order where each value reads the columns as they were.
     *
     * @param array<string, AbstractType> $set
     * @return array<string, AbstractType>
     */
    public function assignments(array $set, Table $target, ?BooleanType $where = null): array;

    /** @param non-empty-list<string> $items */
    public function returning(array $items): string;

    /**
     * The database would react to a conflict on this key and no other.
     *
     * @param list<string> $key
     * @param list<string> $inserted
     */
    public function checkConflictKey(Table $into, array $key, array $inserted): void;

    /** A column of the row that was not inserted: sprintf with the quoted column. $values: the rows are VALUES (…). */
    public function excluded(bool $values): string;

    /** The rows of an insert that has an ON CONFLICT. */
    public function conflicting(string $rows, bool $values): string;

    /**
     * ON CONFLICT … DO NOTHING ($set null) or DO UPDATE.
     *
     * @param string $table quoted
     * @param list<string> $key quoted
     * @param string $first a quoted column of the insert
     * @param array<string, string>|null $set quoted column => value
     */
    public function onConflict(string $table, array $key, string $first, ?array $set, ?string $where): string;
}
