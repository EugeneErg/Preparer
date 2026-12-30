<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Type\RowsType;
use EugeneErg\Preparer\Query\Shape;
use EugeneErg\Preparer\Expression\Function\RowsList;
use EugeneErg\Preparer\Expression\Function\RowTexts;
use EugeneErg\Preparer\Expression\Param;
use EugeneErg\Preparer\Query\DeleteQuery;
use EugeneErg\Preparer\Query\Change;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\MergeQuery;
use EugeneErg\Preparer\Query\UpdateQuery;
use EugeneErg\Preparer\Query\GroupingSets;
use EugeneErg\Preparer\Query\Join;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Query\Regression;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\SeveralChanges;
use EugeneErg\Preparer\Query\Window;
use EugeneErg\Preparer\Enum\Nulls;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Aggregate\AnyValue;
use EugeneErg\Preparer\Expression\Aggregate\Avg;
use EugeneErg\Preparer\Expression\Aggregate\BoolAnd;
use EugeneErg\Preparer\Expression\Aggregate\BoolOr;
use EugeneErg\Preparer\Expression\Aggregate\BitAnd;
use EugeneErg\Preparer\Expression\Aggregate\BitOr;
use EugeneErg\Preparer\Expression\Aggregate\BitXor;
use EugeneErg\Preparer\Expression\Bits;
use EugeneErg\Preparer\Expression\Aggregate\JsonArrayAgg;
use EugeneErg\Preparer\Expression\Aggregate\JsonObjectAgg;
use EugeneErg\Preparer\Expression\Aggregate\Covariance;
use EugeneErg\Preparer\Expression\Aggregate\Mode;
use EugeneErg\Preparer\Expression\Aggregate\Percentile;
use EugeneErg\Preparer\Expression\Aggregate\StdDev;
use EugeneErg\Preparer\Expression\Aggregate\StringAgg;
use EugeneErg\Preparer\Expression\Aggregate\Variance;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\Not;
use EugeneErg\Preparer\Expression\Aggregate\Count;
use EugeneErg\Preparer\Expression\Aggregate\Max;
use EugeneErg\Preparer\Expression\Aggregate\Min;
use EugeneErg\Preparer\Expression\Aggregate\Sum;
use EugeneErg\Preparer\Expression\Exists;
use EugeneErg\Preparer\Expression\Walk;
use EugeneErg\Preparer\Expression\Aggregate\Aggregate;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\WindowFunction;
use InvalidArgumentException;
use LogicException;
use EugeneErg\Preparer\Syntax\Embeddable;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Type\JsonType;
use EugeneErg\Preparer\Type\NumericType;
use EugeneErg\Preparer\Type\StringType;

/**
 * Rows being described: FROM, WHERE, GROUP BY… A source, as a table is: put it into another query's from(). What is
 * taken of them is said apart from them: new SelectQuery(['id' => $orders->id], $rows) is a query to run.
 *
 * It is a builder compared by instance: fields and aggregates point at it, so it is changed in place
 * rather than copied. Nothing here decides aliases or where values are computed — the compiler does,
 * by the rules of docs/placement.md.
 */
final class Rows implements Source
{
    use Embeddable;

    private const COPY = 'copy';
    private const REUSE = 'reuse';
    private const HANDLE = 'handle';

    /** @var list<Join> */
    private array $joins = [];

    /** @var list<BooleanType> */
    private array $where = [];

    /** @var list<BooleanType> */
    private array $having = [];

    /** @var list<AbstractType> */
    private array $groupBy = [];

    /** @var list<AbstractType> */
    private array $distinctOn = [];

    /** @var list<GroupingSets> ROLLUP, CUBE, GROUPING SETS: each grouping of one with each of the others */
    private array $groupings = [];

    /** @var list<AbstractType> what stands in GROUP BY beside them */
    private array $plainGroups = [];

    /** @var list<Order> */
    private array $orderBy = [];

    /** @var array<string, AbstractType> of a query with a list: what is taken of the rows of $listed */
    private array $select = [];

    /** @var array{LockMode, LockWait, list<Source>}|null */
    private ?array $lock = null;

    /** For an occurrence (copy, reuse) or a handle (of()): the query it stands for. */
    private ?self $origin = null;

    private ?string $role = null;

    /** For a query with a list: the rows it is taken of. Fields, aggregates and windows point at them. */
    private ?self $listed = null;

    /** @var array<int, Source> for an occurrence: source id inside the origin => its handle here */
    private array $handles = [];

    /** Sql::param('n') is a number given when the query is run. */
    public readonly int|Param|null $limit;

    public readonly int|Param $offset;

    public function __construct(
        public readonly bool $distinct = false,
        int|Param|AbstractType|null $limit = null,
        int|Param|AbstractType $offset = 0,
        /** With the last of $limit rows come all that are equal to it by orderBy(): FETCH FIRST n ROWS WITH TIES. */
        public readonly bool $ties = false,
    ) {
        $this->limit = $limit === null ? null : Param::count($limit);
        $this->offset = Param::count($offset);

        if ($ties && $limit === null) {
            throw new InvalidArgumentException('ties is of a limit: new Rows(limit: 3, ties: true).');
        }
    }

    /**
     * new Rows() as it is made: one row without columns.
     *
     * @internal
     */
    public function isNothing(): bool
    {
        return $this->origin === null && $this->joins === [] && $this->where === [] && $this->having === [] && $this->groupBy === [] && $this->getGrouping() === null
            && $this->select === [] && $this->limit === null && $this->offset === 0;
    }

    /**
     * The one source these are the rows of, all of them as they are; null — anything else.
     *
     * @internal
     */
    public function only(): ?Source
    {
        $only = count($this->joins) === 1 && $this->joins[0]->on === null && $this->joins[0]->type === JoinType::Inner ? $this->joins[0]->source : null;

        return $only !== null && $this->origin === null && $this->where === [] && $this->having === [] && $this->groupBy === [] && $this->getGrouping() === null
            && $this->orderBy === [] && !$this->distinct && $this->distinctOn === [] && $this->limit === null && $this->offset === 0 && $this->lock === null ? $only : null;
    }

    /**
     * It gives one row at most.
     *
     * @internal
     */
    public function isOne(): bool
    {
        return $this->limit === 1 && !$this->ties;
    }

    /**
     * The same query, evaluated once more: as if it were written twice in SQL (docs/queries.md, §1).
     * A query that gives the same rows each time is still written once, in WITH; one with randomness
     * (Sql::random(), limit without a full order…) is written twice, and the rows may differ.
     * Its sources: of($orders); its aggregates and windows: $copy->count(), $copy->window().
     * It follows later changes of this query and is itself read-only.
     */
    public function copy(): self
    {
        return $this->occurrence(self::COPY);
    }

    /**
     * The very rows of this query, read once more: computed once (WITH) and read in both places,
     * also when the query has randomness. Where WITH cannot hold the query (it reads its outside) and
     * the rows could differ, the compiler refuses (E15) instead of computing it twice.
     */
    public function reuse(): self
    {
        return $this->occurrence(self::REUSE);
    }

    /**
     * A source of this query as seen inside this occurrence: $copy->of($orders)->total.
     * On the query itself, the source itself.
     *
     * @template T of Source
     * @param T $source
     * @return T
     */
    public function of(Source $source): Source
    {
        if ($this->origin === null || $this->role === self::HANDLE) {
            return $source;
        }

        $id = spl_object_id($source);

        if (isset($this->handles[$id])) {
            /** @var T */
            return $this->handles[$id];
        }

        if (!in_array($source, Walk::allSources($this->origin), true) || $source === $this->origin) {
            throw new InvalidArgumentException('of() takes a source from inside the copied query.');
        }

        /** @var T */
        return $this->handles[$id] = $this->handleFor($source);
    }

    private function handleFor(Source $source): Source
    {
        return match (true) {
            $source instanceof Table => $source->copy(),
            $source instanceof View => new View($source->getName(), $source->getQuery(), $source->getSchema(), $source->isMaterialized(), $source->getColumns()),
            $source instanceof Values => new Values(...$source->rows),
            $source instanceof Union => $source->twin(),
            $source instanceof \EugeneErg\Preparer\Source\Unnest => $source->named($source->names),
            $source instanceof \EugeneErg\Preparer\Source\Series => $source->named($source->name),
            $source instanceof Recursive, $source instanceof \EugeneErg\Preparer\Source\Changed => $source->reuse(),
            $source instanceof self => self::handleOf($source),
            default => throw new InvalidArgumentException('of() does not know ' . $source::class . '.'),
        };
    }

    /** @internal the query an occurrence or a handle stands for */
    public function getOrigin(): ?self
    {
        return $this->origin ?? $this->listed?->origin;
    }

    /** @internal */
    public function isReuse(): bool
    {
        return ($this->listed ?? $this)->role === self::REUSE;
    }

    /** @internal a handle from of(): it stands for its origin inside an occurrence, it is not one itself */
    public function isHandle(): bool
    {
        return $this->role === self::HANDLE;
    }

    /**
     * @internal
     * @return array<int, Source> source id inside the origin => handle
     */
    public function getHandles(): array
    {
        return ($this->listed ?? $this)->handles;
    }

    /** @param Source|Change $source rows, or a change: the rows it changed, their columns those of its table (docs/returning.md) */
    public function from(Source|Change $source, ?BooleanType $on = null, JoinType $joinType = JoinType::Inner): self
    {
        $this->assertOwn();
        $this->joins[] = new Join($source instanceof Change ? new Changed($source->read()) : $source, $joinType, $on?->expression);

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
    public function correlate(Source $source, ?BooleanType $on = null): self
    {
        $rows = self::attached($source, $on);
        $this->from($rows, $on, JoinType::Correlate);

        return $rows;
    }

    /**
     * @internal the rows a source is attached with: a query itself — but one of a number of rows is taken whole, and the
     * condition is asked of what it gives, not before it is counted off
     */
    public static function attached(Source $source, ?BooleanType $on): self
    {
        return $source instanceof self && ($on === null || !Walk::counted($source)) ? $source : (new self())->from($source);
    }

    /** A condition on an aggregate of this query goes to HAVING by itself (П5). */
    public function where(BooleanType $condition): self
    {
        $this->assertOwn();
        $this->where[] = $condition;

        return $this;
    }

    public function having(BooleanType $condition): self
    {
        $this->assertOwn();
        $this->having[] = $condition;

        return $this;
    }

    /** GROUP BY a, b. Beside a ROLLUP, a CUBE or GROUPING SETS — in each of their groupings: GROUP BY a, ROLLUP (b). */
    public function groupBy(AbstractType ...$values): self
    {
        $this->assertOwn();
        array_push($this->groupBy, ...array_values($values));
        array_push($this->plainGroups, ...array_values($values));

        return $this;
    }

    /**
     * GROUP BY ROLLUP (a, b): the groups by a and b, subtotals by a, and the grand total — the rolled-up
     * columns are NULL in the subtotal rows (grouping($a) tells such a NULL from a NULL value). A list is
     * one step: groupByRollup([$a, $b], $c) — ROLLUP ((a, b), c).
     *
     * @param AbstractType|list<AbstractType> ...$values
     */
    public function groupByRollup(AbstractType|array ...$values): self
    {
        return $this->grouped('ROLLUP', array_values($values));
    }

    /**
     * GROUP BY CUBE (a, b): every combination of the columns, or of lists of them.
     *
     * @param AbstractType|list<AbstractType> ...$values
     */
    public function groupByCube(AbstractType|array ...$values): self
    {
        return $this->grouped('CUBE', array_values($values));
    }

    /**
     * GROUP BY GROUPING SETS ((a, b), (a), ()): exactly these groupings, one after another.
     *
     * @param list<AbstractType> ...$sets
     */
    public function groupingSets(array ...$sets): self
    {
        return $this->grouped('GROUPING SETS', array_values($sets));
    }

    /** @return array{string, list<list<AbstractType>>}|null */
    public function getGrouping(): ?array
    {
        if ($this->definition() !== null) {
            return $this->definition()->getGrouping();
        }

        return match (count($this->groupings)) {
            0 => null,
            1 => $this->plainGroups === [] ? $this->groupings[0]->written() : ['GROUPING SETS', GroupingSets::product($this->plainGroups, $this->groupings)],
            default => ['GROUPING SETS', GroupingSets::product($this->plainGroups, $this->groupings)],
        };
    }

    /** 1 in the rows where $value is rolled up (a subtotal), 0 elsewhere. */
    public function grouping(AbstractType $value): NumericType
    {
        return new NumericType(new Call(Func::Grouping, SqlType::Integer, null, $value->expression));
    }

    /** NULLs, unless $nulls says otherwise, are greater than any value: last ascending, first descending. */
    public function orderBy(AbstractType $value, bool $desc = false, ?Nulls $nulls = null): self
    {
        $this->assertOwn();
        $this->orderBy[] = new Order($value->expression, $desc, $nulls);

        return $this;
    }

    /**
     * DISTINCT ON (…): of the rows with the same values here one, the first by orderBy() — the dearest order of each
     * user, whole. The query's limit is of these rows.
     *
     *     $q->distinctOn($o->user_id)->orderBy($o->user_id)->orderBy($o->total, desc: true);
     *
     * As in PostgreSQL, orderBy() begins with these values; without it any row of each is taken, and so are rows equal
     * by the whole order. In MySQL it is written with ROW_NUMBER().
     */
    public function distinctOn(AbstractType $value, AbstractType ...$more): self
    {
        $this->assertOwn();

        if ($this->distinct) {
            throw new InvalidArgumentException('DISTINCT and DISTINCT ON are not taken together: one is of whole rows, the other of the values named.');
        }

        array_push($this->distinctOn, $value, ...array_values($more));

        return $this;
    }

    /** @return list<AbstractType> */
    public function getDistinctOn(): array
    {
        return $this->definition()?->getDistinctOn() ?? $this->distinctOn;
    }

    /**
     * What says which row of each is the first: orderBy() after the values of distinctOn(), which it begins with.
     *
     * @internal
     * @return list<Order>
     */
    public function orderOfFirst(): array
    {
        $by = array_unique(array_map(static fn (AbstractType $v): string => (string) $v->expression->identity(), $this->getDistinctOn()));
        $order = $this->getOrderBy();
        $begins = array_map(static fn (Order $o): string => (string) $o->value->identity(), array_slice($order, 0, count($by)));

        if ($order !== [] && array_diff($by, $begins) !== []) {
            throw new LogicException(
                'ORDER BY begins with what DISTINCT ON names, then says which row of each is the first: DISTINCT ON (user_id) … ORDER BY user_id, total DESC.'
                . ' To order the result otherwise, number the rows: SELECT … FROM (FROM orders) x WHERE x.row_number() OVER (PARTITION BY x.user_id ORDER BY x.id) = 1 ORDER BY x.total.',
            );
        }

        if ($this->getLock() !== null) {
            throw new LogicException('Rows of DISTINCT ON are not locked: FOR … is of the rows of a plain SELECT.');
        }

        return array_slice($order, count($by));
    }

    /**
     * new SelectQuery($values, $this), at the end of a chain: the query to run. It is no source and no value, so there is
     * nowhere to put it inside another query.
     *
     * @param array<string, AbstractType|array<array-key, mixed>> $values alias => value
     */
    #[\NoDiscard('select() changes nothing here: it returns the query to run.')]
    public function select(array $values): SelectQuery
    {
        return new SelectQuery($values, $this);
    }

    /**
     * new InsertQuery($table, new SelectQuery($values, $this)): a row of $table for each of these. new Rows() of nothing is one row:
     *
     *     (new Rows())->insert($orders, ['user_id' => 5, 'total' => 100]);
     *     $old->insert($archive, ['id' => $orders->id, 'total' => $orders->total]);
     *
     * @param array<string, AbstractType|int|float|string|bool|\DateTimeInterface|\BackedEnum|\DateInterval|\EugeneErg\Preparer\Range|\EugeneErg\Preparer\MultiRange|\EugeneErg\Preparer\Inet|\EugeneErg\Preparer\Geometry|\EugeneErg\Preparer\PlaneFigure|list<mixed>|null> $values column => value
     */
    #[\NoDiscard('insert() inserts nothing by itself: it returns the statement to run.')]
    public function insert(Table $table, array $values): InsertQuery
    {
        return new InsertQuery($table, new SelectQuery(AbstractType::ofValues($values), $this));
    }

    /**
     * new UpdateQuery($table, new SelectQuery($values, $this)): changes the rows of $table that are in these.
     *
     * @param array<string, AbstractType|int|float|string|bool|\DateTimeInterface|\BackedEnum|\DateInterval|\EugeneErg\Preparer\Range|\EugeneErg\Preparer\MultiRange|\EugeneErg\Preparer\Inet|\EugeneErg\Preparer\Geometry|\EugeneErg\Preparer\PlaneFigure|list<mixed>|null> $values column => value
     */
    #[\NoDiscard('update() changes nothing by itself: it returns the statement to run.')]
    public function update(Table $table, array $values): UpdateQuery
    {
        return new UpdateQuery($table, new SelectQuery(AbstractType::ofValues($values), $this));
    }

    /**
     * new DeleteQuery($table, $this): deletes the rows of $table that are in these; of several tables — SeveralChanges, one
     * statement for all.
     */
    #[\NoDiscard('delete() deletes nothing by itself: it returns the statement to run.')]
    public function delete(Table $table, Table ...$more): DeleteQuery|SeveralChanges
    {
        $first = new DeleteQuery($table, $this);

        return $more === [] ? $first : new SeveralChanges($first, ...array_map(fn (Table $t): DeleteQuery => new DeleteQuery($t, $this), array_values($more)));
    }

    /**
     * new MergeQuery($table, $this, $on): these rows brought into $table, each to its pair by $on; what is done with a
     * pair and with a row that has none say when…() (docs/merge.md):
     *
     *     (new Rows())->from($delivery)->merge($stock, $delivery->id->equals($stock->id))
     *         ->whenMatchedUpdate(['amount' => $delivery->amount])
     *         ->whenNotMatchedInsert(['id' => $delivery->id, 'amount' => $delivery->amount]);
     */
    #[\NoDiscard('merge() changes nothing by itself: it returns the statement to run.')]
    public function merge(Table $table, BooleanType $on): MergeQuery
    {
        return new MergeQuery($table, $this->only() ?? $this, $on);
    }

    /**
     * These rows with a list, as one object: what a SelectQuery is made of, and a subquery of SQL that a database wrote.
     *
     * @internal
     * @param array<string, AbstractType> $values alias => value
     */
    public function listed(array $values): self
    {
        $listed = new self($this->distinct, $this->limit, $this->offset, $this->ties);
        $listed->listed = $this->listed ?? $this;
        $listed->select = $values;

        return $listed;
    }

    /**
     * One more column of a query with a list.
     *
     * @internal
     */
    public function listMore(string $name, AbstractType $value): void
    {
        $this->select[$name] = $value;
    }

    /** @internal the query its fields, aggregates and windows point at: itself, but for one with a list and for a copy */
    public function rows(): self
    {
        return $this->listed?->rows() ?? ($this->role === self::HANDLE ? $this : $this->origin?->rows() ?? $this);
    }

    /** @internal what a list is taken of: a query or a copy of one; else the query itself */
    public function getListed(): self
    {
        return $this->listed ?? $this;
    }

    /**
     * This query with its columns named otherwise, by their places.
     *
     * @internal
     * @param list<string> $names
     */
    public function renamed(array $names): self
    {
        return $this->listed(array_combine($names, array_values($this->select)));
    }

    /**
     * @internal
     *
     * A column of a query with a list, by its name, for the query that reads it: x.total. A computed one is the
     * column itself, not the computation again — NULL where a LEFT JOIN finds no row, also for COALESCE(…, 0) and 1.
     */
    public function column(string $name): AbstractType
    {
        $value = $this->getSelect()[$name] ?? throw new InvalidArgumentException(sprintf('The query selects no "%s".', $name));

        // a plain column and an aggregate are lifted out as they are (docs/placement.md)
        return $this->origin === null && ($value->expression instanceof Field || $value->expression instanceof Aggregate || $value->expression instanceof WindowFunction)
            ? $value
            : AbstractType::of(new Field($this, $name, $value->expression->sqlType()));
    }

    /** EXISTS (this query): use it in where() of another query instead of putting this one into from(). */
    public function exists(): BooleanType
    {
        return new BooleanType(new Exists($this));
    }

    /**
     * TRUE when the condition holds for every row of this query (also when there are none), FALSE
     * otherwise — never NULL: a row where it is unknown (a NULL in it) fails, as in Assert's each().
     * The condition reads this query's sources and the outer ones: $books->every($t->price->less($b->price)).
     */
    public function every(BooleanType $condition): BooleanType
    {
        $rows = (new self())->from($this)->where(new BooleanType(new Call(Func::IsNotTrue, SqlType::Boolean, null, $condition->expression)));

        return new BooleanType(new Not(new Exists($rows)));
    }

    /** TRUE when the condition holds for some row of this query, FALSE otherwise (no rows, or unknown everywhere). */
    public function some(BooleanType $condition): BooleanType
    {
        return new BooleanType(new Exists((new self())->from($this)->where($condition)));
    }

    /**
     * COUNT over the rows of this query, wherever it is used (Р1). 0 over no rows. With a value — of the rows where it is
     * not NULL; different pairs are counted by ->count([$o->city, $o->street], distinct: true).
     *
     * @param AbstractType|non-empty-list<AbstractType>|null $value
     */
    public function count(AbstractType|array|null $value = null, bool $distinct = false, ?BooleanType $filter = null): NumericType
    {
        $values = array_map(static fn (AbstractType $v): \EugeneErg\Preparer\Expression\Expression => $v->expression, is_array($value) ? $value : array_filter([$value]));

        return new NumericType(new Count($this, $values[0] ?? null, $distinct, $filter?->expression, array_slice($values, 1)));
    }

    /** NULL over no rows, as in SQL. */
    public function sum(NumericType $value, bool $distinct = false, ?BooleanType $filter = null): NumericType
    {
        return new NumericType(new Sum($this, $value->expression, $distinct, $filter?->expression));
    }

    /** NULL over no rows, as in SQL. */
    public function avg(NumericType $value, bool $distinct = false, ?BooleanType $filter = null): NumericType
    {
        return new NumericType(new Avg($this, $value->expression, $distinct, $filter?->expression));
    }

    /**
     * ANY_VALUE: one of the values that are not NULL, whichever, NULL when there are none. For what is the same in all the
     * rows of a group, and is not in groupBy().
     *
     * @template T of AbstractType
     * @param T $value
     * @return T
     */
    public function anyValue(AbstractType $value, ?BooleanType $filter = null): AbstractType
    {
        return new ($value::class)(new AnyValue($this, $value->expression, $filter?->expression));
    }

    /**
     * @template T of AbstractType
     * @param T $value
     * @return T
     */
    public function min(AbstractType $value, ?BooleanType $filter = null): AbstractType
    {
        return new ($value::class)(new Min($this, $value->expression, false, $filter?->expression));
    }

    /**
     * @template T of AbstractType
     * @param T $value
     * @return T
     */
    public function max(AbstractType $value, ?BooleanType $filter = null): AbstractType
    {
        return new ($value::class)(new Max($this, $value->expression, false, $filter?->expression));
    }

    /**
     * The values joined by $separator, in the order given by $orderBy (values, or [value, true] for
     * descending); NULLs skipped, NULL over no rows. MySQL's 1024-byte limit is lifted for the statement.
     *
     * @param list<AbstractType|array{AbstractType, bool}|array{AbstractType, bool, Nulls}> $orderBy
     */
    public function stringAgg(StringType $value, string $separator = ',', array $orderBy = [], bool $distinct = false, ?BooleanType $filter = null): StringType
    {
        $order = array_map(
            static fn (AbstractType|array $o): Order => is_array($o) ? new Order($o[0]->expression, $o[1], $o[2] ?? null) : new Order($o->expression),
            $orderBy,
        );

        return new StringType(new StringAgg($this, $value->expression, $separator, $order, $distinct, $filter?->expression));
    }

    /**
     * These rows as one value of a list, an array of them in their order; of no rows it is empty (docs/nested.md):
     *
     *     $own = $q->correlate($orders, $orders->user_id->equals($users->id));
     *     $q->select(['name' => $users->name, 'orders' => $own->list(['id' => $orders->id, 'total' => $orders->total])]);
     *
     * @param array<string, AbstractType|array<array-key, mixed>> $values as select() takes them
     */
    public function list(array $values): RowsType
    {
        $shape = Shape::of($values);

        if ($shape->values === []) {
            throw new InvalidArgumentException('list() of nothing: name what each row has.');
        }

        $row = new RowTexts(...array_map(static fn (AbstractType $v): Expression => $v->expression, array_values($shape->values)));

        return new RowsType(new RowsList($shape, new JsonArrayAgg($this, $row, $this->getOrderBy(), true)));
    }

    /**
     * JSON_ARRAYAGG of the standard: the values as a JSON array, in the order given by $orderBy (as stringAgg() takes it);
     * NULLs are left out, or null with $nulls. NULL over no rows.
     *
     *     $orders->jsonArrayAgg(Sql::jsonObject(['id' => $o->id, 'total' => $o->total]), [[$o->id, true]])
     *
     * @param list<AbstractType|array{AbstractType, bool}|array{AbstractType, bool, Nulls}> $orderBy
     */
    public function jsonArrayAgg(AbstractType $value, array $orderBy = [], bool $nulls = false, ?BooleanType $filter = null): JsonType
    {
        $order = array_map(
            static fn (AbstractType|array $o): Order => is_array($o) ? new Order($o[0]->expression, $o[1], $o[2] ?? null) : new Order($o->expression),
            $orderBy,
        );

        return new JsonType(new JsonArrayAgg($this, $value->expression, $order, $nulls, $filter?->expression));
    }

    /** JSON_OBJECTAGG of the standard: a JSON object, $key => $value of each row; NULL over no rows. */
    public function jsonObjectAgg(AbstractType $key, AbstractType $value, ?BooleanType $filter = null): JsonType
    {
        return new JsonType(new JsonObjectAgg($this, $key->expression, $value->expression, $filter?->expression));
    }

    /**
     * ARRAY_AGG of the standard (docs/arrays.md): the values as an array, in the order given by $orderBy
     * (as stringAgg() takes it); NULLs among them, NULL over no rows.
     *
     * @template E of AbstractType
     * @param E $value
     * @param list<AbstractType|array{AbstractType, bool}|array{AbstractType, bool, Nulls}> $orderBy
     * @return \EugeneErg\Preparer\Type\ArrayType<E>
     */
    public function arrayAgg(AbstractType $value, array $orderBy = [], bool $distinct = false, ?BooleanType $filter = null): \EugeneErg\Preparer\Type\ArrayType
    {
        $order = array_map(
            static fn (AbstractType|array $o): Order => is_array($o) ? new Order($o[0]->expression, $o[1], $o[2] ?? null) : new Order($o->expression),
            $orderBy,
        );
        $of = \EugeneErg\Preparer\Expression\ArrayOf::ofElement($value->expression);

        /** @var \EugeneErg\Preparer\Type\ArrayType<E> */
        return new \EugeneErg\Preparer\Type\ArrayType(new \EugeneErg\Preparer\Expression\Aggregate\ArrayAgg($this, $of->held($value->expression), $of, $order, $distinct, $filter?->expression));
    }

    /**
     * RANGE_AGG(x) of PostgreSQL (docs/ranges.md): the multirange of the ranges (or multiranges) of the group —
     * in order, joined, none empty; NULL over no value.
     *
     * @template E of AbstractType
     * @param \EugeneErg\Preparer\Type\RangeType<E>|\EugeneErg\Preparer\Type\MultiRangeType<E> $value
     * @return \EugeneErg\Preparer\Type\MultiRangeType<E>
     */
    public function rangeAgg(\EugeneErg\Preparer\Type\RangeType|\EugeneErg\Preparer\Type\MultiRangeType $value, ?BooleanType $filter = null): \EugeneErg\Preparer\Type\MultiRangeType
    {
        /** @var \EugeneErg\Preparer\Type\MultiRangeType<E> */
        return new \EugeneErg\Preparer\Type\MultiRangeType(new \EugeneErg\Preparer\Expression\Aggregate\RangeAgg($this, $value->expression, $value->ends(), $filter?->expression));
    }

    /** TRUE when the condition holds in every row; NULL over no rows. */
    public function boolAnd(BooleanType $value, ?BooleanType $filter = null): BooleanType
    {
        return new BooleanType(new BoolAnd($this, $value->expression, false, $filter?->expression));
    }

    /** TRUE when the condition holds in some row; NULL over no rows. */
    public function boolOr(BooleanType $value, ?BooleanType $filter = null): BooleanType
    {
        return new BooleanType(new BoolOr($this, $value->expression, false, $filter?->expression));
    }

    /** The bits that every value has; NULL over no rows. Whole numbers only (docs/functions.md, Bits). */
    public function bitAnd(NumericType $value, ?BooleanType $filter = null): NumericType
    {
        return new NumericType(new BitAnd($this, Bits::whole($value->expression), $filter?->expression));
    }

    /** The bits that some value has; NULL over no rows. Whole numbers only (docs/functions.md, Bits). */
    public function bitOr(NumericType $value, ?BooleanType $filter = null): NumericType
    {
        return new NumericType(new BitOr($this, Bits::whole($value->expression), $filter?->expression));
    }

    /** The bits that an odd number of values has; NULL over no rows. Whole numbers only (docs/functions.md, Bits). */
    public function bitXor(NumericType $value, ?BooleanType $filter = null): NumericType
    {
        return new NumericType(new BitXor($this, Bits::whole($value->expression), $filter?->expression));
    }

    /** The middle of the values: half are not greater. Of an even number — between the two in the middle. */
    public function median(NumericType $value, ?BooleanType $filter = null): NumericType
    {
        return $this->percentileCont($value, 0.5, filter: $filter);
    }

    /** PERCENTILE_CONT($fraction): the value below which that part of them lies, between two where it falls so. */
    public function percentileCont(NumericType $value, float $fraction, bool $desc = false, ?BooleanType $filter = null): NumericType
    {
        return new NumericType(new Percentile($this, new Order($value->expression, $desc), $fraction, true, $filter?->expression));
    }

    /**
     * PERCENTILE_DISC($fraction): the first of the values that this part of them does not pass — one of them, so also a
     * date or a text.
     *
     * @template T of AbstractType
     * @param T $value
     * @return T
     */
    public function percentileDisc(AbstractType $value, float $fraction, bool $desc = false, ?BooleanType $filter = null): AbstractType
    {
        return new ($value::class)(new Percentile($this, new Order($value->expression, $desc), $fraction, false, $filter?->expression));
    }

    /**
     * MODE(): the most frequent of the values, NULLs skipped; of several as frequent — the first by their order.
     *
     * @template T of AbstractType
     * @param T $value
     * @return T
     */
    public function mode(AbstractType $value, bool $desc = false, ?BooleanType $filter = null): AbstractType
    {
        return new ($value::class)(new Mode($this, new Order($value->expression, $desc), $filter?->expression));
    }

    /** CORR: how close two values go together, from -1 (one grows, the other falls) to 1; NULL where one never changes. */
    public function corr(NumericType $value, NumericType $other, ?BooleanType $filter = null): NumericType
    {
        return new NumericType(new Covariance($this, Covariance::CORR, $value->expression, $other->expression, $filter?->expression));
    }

    /** COVAR_SAMP: the covariance of a sample; NULL over fewer than two rows. $population: COVAR_POP, the rows are all there is. */
    public function covariance(NumericType $value, NumericType $other, ?BooleanType $filter = null, bool $population = false): NumericType
    {
        return new NumericType(new Covariance($this, $population ? Covariance::POPULATION : Covariance::SAMPLE, $value->expression, $other->expression, $filter?->expression));
    }

    /**
     * The straight line that $y goes by when $x changes, REGR_SLOPE(y, x) and the like:
     *
     *     $line = $rows->regression($orders->total, $orders->items);
     *     $line->slope(), $line->intercept(), $line->r2()
     */
    public function regression(NumericType $y, NumericType $x, ?BooleanType $filter = null): Regression
    {
        return new Regression($this, $y, $x, $filter);
    }

    /** STDDEV_SAMP: the standard deviation of a sample; NULL over fewer than two rows. $population: STDDEV_POP, the rows are all there is. */
    public function stdDev(NumericType $value, ?BooleanType $filter = null, bool $population = false): NumericType
    {
        return new NumericType(new StdDev($this, $value->expression, $filter?->expression, $population));
    }

    /** VAR_SAMP: the variance of a sample; NULL over fewer than two rows. $population: VAR_POP, the rows are all there is. */
    public function variance(NumericType $value, ?BooleanType $filter = null, bool $population = false): NumericType
    {
        return new NumericType(new Variance($this, $value->expression, $filter?->expression, $population));
    }

    /**
     * A locking read: FOR UPDATE / FOR SHARE … [OF …] [NOWAIT | SKIP LOCKED]. $of: only the rows of these
     * sources of this query's own from(); without — of all of them (docs/queries.md, §5).
     */
    public function lock(LockMode $mode = LockMode::Update, LockWait $wait = LockWait::Wait, Source ...$of): self
    {
        $this->assertOwn();
        $this->lock = [$mode, $wait, array_values($of)];

        return $this;
    }

    /** @return array{LockMode, LockWait, list<Source>}|null */
    public function getLock(): ?array
    {
        return $this->definition()?->getLock() ?? $this->lock;
    }

    /** A window over the rows of this query, for row numbers, ranks, running totals (docs/queries.md, §3). */
    public function window(): Window
    {
        return new Window($this);
    }

    /** @return list<Join> */
    public function getJoins(): array
    {
        return $this->definition()?->getJoins() ?? $this->joins;
    }

    /** @return list<BooleanType> */
    public function getWhere(): array
    {
        return $this->definition()?->getWhere() ?? $this->where;
    }

    /** @return list<BooleanType> */
    public function getHaving(): array
    {
        return $this->definition()?->getHaving() ?? $this->having;
    }

    /** @return list<AbstractType> */
    public function getGroupBy(): array
    {
        return $this->definition()?->getGroupBy() ?? $this->groupBy;
    }

    /** @return list<Order> */
    public function getOrderBy(): array
    {
        return $this->definition()?->getOrderBy() ?? $this->orderBy;
    }

    /** @return array<string, AbstractType> */
    public function getSelect(): array
    {
        return $this->origin?->getSelect() ?? $this->select;
    }

    /** @param list<AbstractType|list<AbstractType>> $steps */
    private function grouped(string $mode, array $steps): self
    {
        $this->assertOwn();
        $this->groupings[] = $grouping = new GroupingSets($mode, array_map(static fn (AbstractType|array $s): array => is_array($s) ? $s : [$s], $steps));

        // every grouped value: what may stand next to aggregates
        $this->groupBy = GroupingSets::once([...$this->groupBy, ...array_merge([], ...$grouping->steps)]);

        return $this;
    }

    /** What says what this query is, when another does. */
    private function definition(): ?self
    {
        return $this->listed ?? $this->origin;
    }

    private function occurrence(string $role): self
    {
        if ($this->origin !== null) {
            throw new LogicException('copy() and reuse() are taken from the query itself, not from its copy.');
        }

        $occurrence = new self($this->distinct, $this->limit, $this->offset, $this->ties);
        $occurrence->origin = $this;
        $occurrence->role = $role;

        return $occurrence;
    }

    private static function handleOf(self $query): self
    {
        $handle = new self($query->distinct, $query->limit, $query->offset, $query->ties);
        $handle->origin = $query;
        $handle->role = self::HANDLE;

        return $handle;
    }

    private function assertOwn(): void
    {
        if ($this->listed !== null) {
            throw new LogicException('A list is said last: change the query it is taken of.');
        }

        if ($this->origin !== null) {
            throw new LogicException('A copy follows its query and is not changed itself: change the query.');
        }
    }
}
