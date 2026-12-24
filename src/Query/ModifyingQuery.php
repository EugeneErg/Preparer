<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Expression\Param;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\Nulls;
use EugeneErg\Preparer\Source\Changed;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use LogicException;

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

    /** @var list<Order> */
    private array $orderBy = [];

    public readonly int|Param|null $limit;

    /**
     * With $rows it changes the rows of $target that are in them, each once — the very ones a SelectQuery of them shows:
     *
     *     $old = (new Rows())->from($orders)->where($orders->created_at->less($date));
     *     $db->fetchAll(new SelectQuery(['id' => $orders->id], $old));
     *     $db->execute(new DeleteQuery($orders, $old));
     *
     * They are taken as they are now: later changes of $rows are not in it. Their limit and order are those of the change.
     *
     * @param int|Param|AbstractType|null $limit change that many rows at most: the first by orderBy(), or any (docs/queries.md)
     */
    public function __construct(public readonly Table $target, ?Rows $rows = null, int|Param|AbstractType|null $limit = null)
    {
        if ($rows !== null && $limit !== null) {
            throw new LogicException('A limit is of the rows: new Rows(limit: 1000).');
        }

        $this->limit = match (true) {
            $rows !== null => $rows->limit,
            $limit === null => null,
            default => Param::count($limit),
        };

        if ($rows !== null) {
            RowsOfTable::into($this, $rows, $target);
        }
    }

    public function from(Source $source, ?BooleanType $on = null, JoinType $joinType = JoinType::Inner): static
    {
        $this->joins[] = new Join($source, $joinType, $on?->expression);

        return $this;
    }

    /**
     * The rows of $source that are of each row of this query: attached, they neither filter it nor multiply it. What is
     * returned is these rows, to be asked in a list and in where():
     *
     *     $orders = $q->correlate($o, $o->user_id->equals($u->id));
     *     new SelectQuery(['orders' => $orders->count(), 'spent' => $orders->sum($o->total)], $q->where($orders->exists()));
     *
     * Rows of an order and a number — a Rows with orderBy() and limit, its link in its own where() (docs/queries.md).
     */
    public function correlate(Source $source, ?BooleanType $on = null): Rows
    {
        $rows = Rows::attached($source, $on);
        $this->from($rows, $on, JoinType::Correlate);

        return $rows;
    }

    public function where(BooleanType $condition): static
    {
        $this->where[] = $condition;

        return $this;
    }

    /** Which rows are the first $limit. */
    public function orderBy(AbstractType $value, bool $desc = false, ?Nulls $nulls = null): static
    {
        if ($this->limit === null) {
            throw new LogicException('The order of a change says which rows its limit takes: new DeleteQuery($table, limit: 1000).');
        }

        $this->orderBy[] = new Order($value->expression, $desc, $nulls);

        return $this;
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

    /** @return list<Order> */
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
