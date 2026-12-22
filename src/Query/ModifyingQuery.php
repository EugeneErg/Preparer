<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;

/**
 * UPDATE and DELETE: a target table, other sources and conditions (docs/placement.md, §8).
 *
 * Every target row is changed at most once. Ordinary sources (Inner) only filter the target rows;
 * a value from another source comes through Correlate: one value per target row.
 */
abstract class ModifyingQuery implements Statement
{
    /** @var list<Join> */
    private array $joins = [];

    /** @var list<BooleanType> */
    private array $where = [];

    /** @var array<string, AbstractType> */
    private array $returning = [];

    public function __construct(public readonly Table $target)
    {
    }

    public function from(Source $source, ?BooleanType $on = null, JoinType $joinType = JoinType::Inner): static
    {
        $this->joins[] = new Join($source, $joinType, $on?->expression);

        return $this;
    }

    /**
     * The rows of $source that are of each row of this query: attached, they neither filter it nor multiply it. What is
     * returned is these rows, to be asked in select() and where():
     *
     *     $orders = $q->correlate($o, $o->user_id->equals($u->id));
     *     $q->where($orders->exists())->select(['orders' => $orders->count(), 'spent' => $orders->sum($o->total)]);
     *
     * Rows of an order and a number — a SelectQuery with orderBy() and limit, its link in its own where() (docs/queries.md).
     */
    public function correlate(Source $source, ?BooleanType $on = null): SelectQuery
    {
        $rows = $source instanceof SelectQuery ? $source : (new SelectQuery())->from($source);
        $this->from($rows, $on, JoinType::Correlate);

        return $rows;
    }

    public function where(BooleanType $condition): static
    {
        $this->where[] = $condition;

        return $this;
    }

    /**
     * PostgreSQL only.
     *
     * @param array<string, AbstractType> $values alias => value
     */
    public function returning(array $values): static
    {
        $this->returning = array_merge($this->returning, $values);

        return $this;
    }

    /** @return list<Join> */
    public function getJoins(): array
    {
        return $this->joins;
    }

    /** @return list<BooleanType> */
    public function getWhere(): array
    {
        return $this->where;
    }

    /** @return array<string, AbstractType> */
    public function getReturning(): array
    {
        return $this->returning;
    }
}
