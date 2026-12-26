<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use InvalidArgumentException;

/**
 * How the database is going to do a query: which index it takes, how many rows it reads (docs/explain.md).
 *
 *     $db->fetchValue(new Explain($query));                 // the plan, a text as the database writes it
 *     $db->fetchValue(new Explain($query, analyze: true));  // the query is run, a change is made; the plan says the time
 */
final readonly class Explain implements Statement
{
    /** The one column of its answer, and the one row. */
    public const PLAN = 'plan';

    public SelectQuery|Change $query;

    public function __construct(Statement $query, public bool $analyze = false)
    {
        $query = $query instanceof SelectQuery ? $query->statement() : $query;
        $this->query = $query instanceof SelectQuery || $query instanceof Change
            ? $query
            : throw new InvalidArgumentException('A plan is of a query: a SELECT, INSERT, UPDATE, DELETE or MERGE.');
    }
}
