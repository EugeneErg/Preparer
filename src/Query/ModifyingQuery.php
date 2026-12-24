<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Expression\Param;
use EugeneErg\Preparer\Source\Changed;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;

/**
 * UPDATE and DELETE: a target table and the rows of it that are changed (docs/placement.md, §8).
 *
 * Every target row is changed at most once. Sources beside the table only filter its rows; a value from another source
 * comes through correlate(): one value per target row.
 */
abstract class ModifyingQuery implements Statement
{
    /** @var list<Join> */
    private readonly array $joins;

    /** @var list<BooleanType> */
    private readonly array $where;

    /** @var list<Order> */
    private readonly array $orderBy;

    /** @var array<string, AbstractType> */
    private array $returning = [];

    /** @internal */
    public readonly int|Param|null $limit;

    /**
     * The rows of $target that are in $rows, each once — the very ones a SelectQuery of them shows; without $rows all of
     * the table. They are taken as they are now: later changes of $rows are not in it.
     */
    protected function __construct(public readonly Table $target, Rows|RowsOfTable|null $rows)
    {
        $of = $rows instanceof Rows ? RowsOfTable::of($rows, $target) : $rows;
        $this->joins = $of->joins ?? [];
        $this->where = $of->where ?? [];
        $this->orderBy = $of->orderBy ?? [];
        $this->limit = $of?->limit;
    }

    /**
     * What the rows are now, or were before a DELETE; in MySQL by Connection only (docs/returning.md).
     *
     * @param array<string, AbstractType> $values alias => value
     */
    public function returning(array $values): static
    {
        $this->returning = array_merge($this->returning, $values);

        return $this;
    }

    /** The rows it returns, for another statement to read: its source (docs/returning.md). */
    public function rows(): Changed
    {
        return new Changed($this);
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

    /** @return array<string, AbstractType> */
    public function getReturning(): array
    {
        return $this->returning;
    }
}
