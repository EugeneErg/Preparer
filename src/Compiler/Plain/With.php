<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;

/**
 * An entry of WITH, read by its name.
 *
 * @internal
 */
final class With
{
    public ?Select $body = null;

    /** Instead of the body: a change whose returned rows are read. */
    public Insert|Modify|null $change = null;

    public InsertQuery|ModifyingQuery|null $written = null;

    /** Of a recursive one. */
    public ?Select $step = null;

    public bool $distinct = false;

    /** @var array<int, With> the entries it reads */
    public array $reads = [];

    /**
     * @param list<string> $columns
     * @param bool|null $once computed once for sure (true), or left to the planner (false)
     */
    public function __construct(public readonly string $name, public readonly array $columns, public readonly ?bool $once)
    {
    }
}
