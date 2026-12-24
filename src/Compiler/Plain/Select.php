<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Expression\Param;

/**
 * An ordinary SELECT: its columns are of the sources of its own FROM or of queries around it.
 *
 * @internal
 */
final class Select
{
    /** @var array<string, Value> */
    public array $list = [];

    /** One value without a name: a query that is a value itself; with an empty list — only whether there are rows. */
    public bool $bare = false;

    /** @var list<Join> */
    public array $from = [];

    /** @var list<Value> */
    public array $where = [];

    /** @var list<Value> */
    public array $groupBy = [];

    /** @var array{string, list<list<Value>>}|null ROLLUP, CUBE, GROUPING SETS of the values of $groupBy, … */
    public ?array $grouping = null;

    /** @var list<Value> … inside each group of these */
    public array $keys = [];

    /** Its rows are groups. */
    public bool $grouped = false;

    /** @var list<Value> */
    public array $having = [];

    /** @var list<Order> */
    public array $orderBy = [];

    /** @var list<Value> */
    public array $distinctOn = [];

    /** @var list<Order> */
    public array $first = [];

    public bool $distinct = false;

    public int|Param|null $limit = null;

    public int|Param $offset = 0;

    /** With all that are equal to the last of them by the order. */
    public bool $ties = false;

    /** Read twice, it could give other rows: random(), a limit without a full order. */
    public bool $differs = false;

    /** @var array{LockMode, LockWait, list<Place>}|null */
    public ?array $lock = null;
}
