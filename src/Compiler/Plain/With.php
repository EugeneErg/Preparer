<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\MergeQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;
use EugeneErg\Preparer\Source\TreeOrder;

/**
 * An entry of WITH, read by its name.
 *
 * @internal
 */
final class With
{
    public ?Select $body = null;

    /** Instead of the body: a change whose returned rows are read. */
    public Insert|Modify|Merge|null $change = null;

    public InsertQuery|ModifyingQuery|MergeQuery|null $written = null;

    /** Of a recursive one. */
    public ?Select $step = null;

    public bool $distinct = false;

    /** @var list<string> CYCLE: the columns a row is known by */
    public array $cycle = [];

    /** The column that marks a row met again. */
    public ?string $looped = null;

    /** @var array<string, TreeOrder> SEARCH: the orders asked for, by their columns */
    public array $orders = [];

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
