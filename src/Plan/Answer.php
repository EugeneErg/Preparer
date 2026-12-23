<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Plan;

/** What the database has said to a query of a plan. Who runs the plan gives it back and need not look inside. */
interface Answer
{
    /** @return list<array<string, mixed>> the rows as the driver gives them, column => value; [] where there are none */
    public function rows(): array;

    /** How many rows the query has changed. */
    public function count(): int;

    /** The first number the database has given to the rows just inserted (AUTO_INCREMENT). Asked before the next query. */
    public function lastId(): int;

    /**
     * What the driver knows of the columns, for those whose type the query does not (tables not described):
     * PDO's getColumnMeta(), column => {native_type, …}; [] where it knows nothing.
     *
     * @return array<string, array<string, mixed>>
     */
    public function columns(): array;
}
