<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Expression\Aggregate\Avg;
use EugeneErg\Preparer\Expression\Aggregate\Count;
use EugeneErg\Preparer\Expression\Aggregate\Max;
use EugeneErg\Preparer\Expression\Aggregate\Min;
use EugeneErg\Preparer\Expression\Aggregate\Sum;
use EugeneErg\Preparer\Expression\Exists;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Syntax\Embeddable;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Type\NumericType;

/**
 * A SELECT being described. Also a source: put it into another query's from().
 *
 * It is a builder compared by instance: fields and aggregates point at it, so it is changed in place
 * rather than copied. Nothing here decides aliases or where values are computed — the compiler does,
 * by the rules of docs/placement.md.
 */
final class SelectQuery implements Source, Statement
{
    use Embeddable;

    /** @var list<Join> */
    private array $joins = [];

    /** @var list<BooleanType> */
    private array $where = [];

    /** @var list<BooleanType> */
    private array $having = [];

    /** @var list<AbstractType> */
    private array $groupBy = [];

    /** @var list<Order> */
    private array $orderBy = [];

    /** @var array<string, AbstractType> */
    private array $select = [];

    /** @var array{LockMode, LockWait, list<Source>}|null */
    private ?array $lock = null;

    public function __construct(
        public readonly bool $distinct = false,
        public readonly ?int $limit = null,
        public readonly int $offset = 0,
    ) {
    }

    public function from(Source $source, ?BooleanType $on = null, JoinType $joinType = JoinType::Inner): self
    {
        $this->joins[] = new Join($source, $joinType, $on?->expression);

        return $this;
    }

    /** A condition on an aggregate of this query goes to HAVING by itself (П5). */
    public function where(BooleanType $condition): self
    {
        $this->where[] = $condition;

        return $this;
    }

    public function having(BooleanType $condition): self
    {
        $this->having[] = $condition;

        return $this;
    }

    public function groupBy(AbstractType ...$values): self
    {
        array_push($this->groupBy, ...array_values($values));

        return $this;
    }

    public function orderBy(AbstractType $value, bool $desc = false): self
    {
        $this->orderBy[] = new Order($value->expression, $desc);

        return $this;
    }

    /** @param array<string, AbstractType> $values alias => value */
    public function select(array $values): self
    {
        $this->select = array_merge($this->select, $values);

        return $this;
    }

    /** EXISTS (this query): use it in where() of another query instead of putting this one into from(). */
    public function exists(): BooleanType
    {
        return new BooleanType(new Exists($this));
    }

    /** COUNT over the rows of this query, wherever it is used (Р1). 0 over no rows. */
    public function count(?AbstractType $value = null, bool $distinct = false): NumericType
    {
        return new NumericType(new Count($this, $value?->expression, $distinct));
    }

    /** NULL over no rows, as in SQL. */
    public function sum(NumericType $value, bool $distinct = false): NumericType
    {
        return new NumericType(new Sum($this, $value->expression, $distinct));
    }

    /** NULL over no rows, as in SQL. */
    public function avg(NumericType $value, bool $distinct = false): NumericType
    {
        return new NumericType(new Avg($this, $value->expression, $distinct));
    }

    /**
     * @template T of AbstractType
     * @param T $value
     * @return T
     */
    public function min(AbstractType $value): AbstractType
    {
        return new ($value::class)(new Min($this, $value->expression));
    }

    /**
     * @template T of AbstractType
     * @param T $value
     * @return T
     */
    public function max(AbstractType $value): AbstractType
    {
        return new ($value::class)(new Max($this, $value->expression));
    }

    /**
     * A locking read: FOR UPDATE / FOR SHARE … [OF …] [NOWAIT | SKIP LOCKED]. $of: only the rows of these
     * sources of this query's own from(); without — of all of them (docs/queries.md, §5).
     */
    public function lock(LockMode $mode = LockMode::Update, LockWait $wait = LockWait::Wait, Source ...$of): self
    {
        $this->lock = [$mode, $wait, array_values($of)];

        return $this;
    }

    /** @return array{LockMode, LockWait, list<Source>}|null */
    public function getLock(): ?array
    {
        return $this->lock;
    }

    /** A window over the rows of this query, for row numbers, ranks, running totals (docs/queries.md, §3). */
    public function window(): Window
    {
        return new Window($this);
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

    /** @return list<BooleanType> */
    public function getHaving(): array
    {
        return $this->having;
    }

    /** @return list<AbstractType> */
    public function getGroupBy(): array
    {
        return $this->groupBy;
    }

    /** @return list<Order> */
    public function getOrderBy(): array
    {
        return $this->orderBy;
    }

    /** @return array<string, AbstractType> */
    public function getSelect(): array
    {
        return $this->select;
    }
}
