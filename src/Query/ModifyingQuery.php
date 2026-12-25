<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Compiler\Placement\Walk;
use EugeneErg\Preparer\Expression\Param;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\BooleanType;
use InvalidArgumentException;

/**
 * UPDATE and DELETE: a target table and the rows of it that are changed (docs/placement.md, §8).
 *
 * Every target row is changed at most once. Sources beside the table only filter its rows; a value from another source
 * comes through correlate(): one value per target row.
 */
abstract class ModifyingQuery extends Change
{
    /** @var list<Join> */
    private readonly array $joins;

    /** @var list<BooleanType> */
    private readonly array $where;

    /** @var list<Order> */
    private readonly array $orderBy;

    /** @internal */
    public readonly int|Param|null $limit;

    /**
     * The rows of $target that are in $rows, each once — the very ones a SelectQuery of them shows; without $rows all of
     * the table. They are taken as they are now: later changes of $rows are not in it.
     */
    protected function __construct(public readonly Table $target, Rows|RowsOfTable|null $rows)
    {
        $target->getSample() === null || throw new InvalidArgumentException('A sample is read, not changed: change the table where a row of the sample is, $sample->id->equals($table->id).');
        $of = $rows instanceof Rows ? RowsOfTable::of($rows, $target) : $rows;
        $this->joins = $of->joins ?? [];
        $this->where = $of->where ?? [];
        $this->orderBy = $of->orderBy ?? [];
        $this->limit = $of?->limit;
    }

    public function sources(): array
    {
        return [$this->target, ...array_merge([], ...array_map(static fn (Join $j): array => Walk::subtreeSources($j->source), $this->joins))];
    }

    /**
     * @internal the sources beside the table
     *
     * @return list<Join>
     */
    public function getJoins(): array
    {
        return $this->joins;
    }

    /**
     * @internal
     *
     * @return list<BooleanType>
     */
    public function getWhere(): array
    {
        return $this->where;
    }

    /**
     * @internal which rows are the first of the limit
     *
     * @return list<Order>
     */
    public function getOrderBy(): array
    {
        return $this->orderBy;
    }
}
