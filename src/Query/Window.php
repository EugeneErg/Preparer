<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Source\Rows;
use DateInterval;
use EugeneErg\Preparer\Enum\Exclude;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\WindowFunction;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Type\NumericType;
use InvalidArgumentException;

/**
 * OVER (PARTITION BY … ORDER BY … frame) over the rows of $context — the query window() was called
 * on, as aggregates are counted over the query they were called on (docs/queries.md, §3).
 *
 *     $w = $q->window()->partitionBy($orders->user_id)->orderBy($orders->created_at);
 *     new SelectQuery(['n' => $w->rowNumber(), 'running' => $w->sum($orders->total)], $q);
 *
 * Used in another query, the value is lifted out of $context like a column. In $context's own WHERE,
 * GROUP BY or HAVING it does not exist yet (E17): filter on it in a query that reads $context.
 * Immutable: each method returns a new window.
 */
final readonly class Window
{
    /**
     * @param list<Expression> $partition
     * @param list<Order> $order
     */
    public function __construct(
        public Rows $context,
        public array $partition = [],
        public array $order = [],
        public ?Frame $frame = null,
    ) {
    }

    public function partitionBy(AbstractType ...$values): self
    {
        return new self(
            $this->context,
            [...$this->partition, ...array_map(static fn (AbstractType $v): Expression => $v->expression, array_values($values))],
            $this->order,
            $this->frame,
        );
    }

    public function orderBy(AbstractType $value, bool $desc = false, ?\EugeneErg\Preparer\Enum\Nulls $nulls = null): self
    {
        return new self($this->context, $this->partition, [...$this->order, new Order($value->expression, $desc, $nulls)], $this->frame);
    }

    /**
     * ROWS BETWEEN …: rows relative to the current one. Negative — before it, 0 — the row itself,
     * positive — after it; null start — from the first row, null end — to the last.
     * rows(-2, 0): the two rows before and the current one; rows(null, 0): from the start up to here;
     * rows(-1, 1, Exclude::CurrentRow): its neighbours without it.
     */
    public function rows(?int $start, ?int $end, ?Exclude $exclude = null): self
    {
        return $this->framed(new Frame(Frame::ROWS, $start, $end, $exclude));
    }

    /** GROUPS BETWEEN …: like rows(), but a step is all the rows equal by the order: groups(-1, 0) — the previous value and this one. */
    public function groups(?int $start, ?int $end, ?Exclude $exclude = null): self
    {
        if ($this->order === []) {
            throw new InvalidArgumentException('GROUPS are of rows equal by the order: it needs orderBy().');
        }

        return $this->framed(new Frame(Frame::GROUPS, $start, $end, $exclude));
    }

    /**
     * RANGE BETWEEN …: like rows(), but by the value of the single ORDER BY, not by row count; of dates — by an interval:
     * range(DateInterval::createFromDateString('-7 days'), 0) — the last seven days up to this moment.
     */
    public function range(int|float|DateInterval|null $start, int|float|DateInterval|null $end, ?Exclude $exclude = null): self
    {
        $bound = static fn (int|float|DateInterval|null $b): int|float|Span|null => $b instanceof DateInterval ? Span::of($b) : $b;
        $frame = new Frame(Frame::RANGE, $bound($start), $bound($end), $exclude);

        if ($this->order === [] || count($this->order) > 1 && $frame->measured()) {
            throw new InvalidArgumentException('RANGE with an offset needs exactly one orderBy() value.');
        }

        $type = $this->order[0]->value->sqlType();

        foreach ([$frame->start, $frame->end] as $of) {
            if ($of === null || Frame::side($of) === 0) {
                continue;
            }

            if ($of instanceof Span ? in_array($type, [SqlType::Integer, SqlType::Numeric, SqlType::Float], true) : $type === SqlType::DateTime) {
                throw new InvalidArgumentException($of instanceof Span
                    ? 'RANGE is measured by the value of the order, and it is a number: its bounds are numbers too.'
                    : "RANGE is measured by the value of the order, and it is a date: its bounds are intervals, INTERVAL '7' DAY.");
            }
        }

        return $this->framed($frame);
    }

    /** 1, 2, 3… in window order; rows with equal order get different numbers. */
    public function rowNumber(): NumericType
    {
        return new NumericType(new WindowFunction('ROW_NUMBER', $this, SqlType::Integer));
    }

    /** 1, 2, 2, 4…: equal rows share a rank, then a gap. */
    public function rank(): NumericType
    {
        return new NumericType(new WindowFunction('RANK', $this, SqlType::Integer));
    }

    /** 1, 2, 2, 3…: equal rows share a rank, no gap. */
    public function denseRank(): NumericType
    {
        return new NumericType(new WindowFunction('DENSE_RANK', $this, SqlType::Integer));
    }

    /** (rank - 1) / (rows - 1), from 0 to 1. */
    public function percentRank(): NumericType
    {
        return new NumericType(new WindowFunction('PERCENT_RANK', $this, SqlType::Float));
    }

    /** The share of rows ordered before or equal to this one, above 0 up to 1. */
    public function cumeDist(): NumericType
    {
        return new NumericType(new WindowFunction('CUME_DIST', $this, SqlType::Float));
    }

    /** The number (1…$buckets) of the bucket this row falls into, the rows split as evenly as possible. */
    public function ntile(int $buckets): NumericType
    {
        if ($buckets < 1) {
            throw new InvalidArgumentException('NTILE needs at least one bucket.');
        }

        return new NumericType(new WindowFunction('NTILE', $this, SqlType::Integer, [], [$buckets]));
    }

    /**
     * The value $offset rows before this one; $default (or NULL) where there is no such row.
     * With $ignoreNulls — the $offset-th before it that is not NULL, as in lead(), firstValue() and the others.
     *
     * @template T of AbstractType
     * @param T $value
     * @return T
     */
    public function lag(AbstractType $value, int $offset = 1, int|float|string|bool|null $default = null, bool $ignoreNulls = false): AbstractType
    {
        return $this->shifted('LAG', $value, $offset, $default, $ignoreNulls);
    }

    /**
     * The value $offset rows after this one; $default (or NULL) where there is no such row.
     *
     * @template T of AbstractType
     * @param T $value
     * @return T
     */
    public function lead(AbstractType $value, int $offset = 1, int|float|string|bool|null $default = null, bool $ignoreNulls = false): AbstractType
    {
        return $this->shifted('LEAD', $value, $offset, $default, $ignoreNulls);
    }

    /**
     * @template T of AbstractType
     * @param T $value
     * @return T
     */
    public function firstValue(AbstractType $value, bool $ignoreNulls = false): AbstractType
    {
        return $this->same('FIRST_VALUE', $value, ignoreNulls: $ignoreNulls);
    }

    /**
     * The value of the frame's last row. Without rows(), the frame ends at the current row (and its
     * equals in order) — so set rows(null, null) for the last row of the partition.
     *
     * @template T of AbstractType
     * @param T $value
     * @return T
     */
    public function lastValue(AbstractType $value, bool $ignoreNulls = false): AbstractType
    {
        return $this->same('LAST_VALUE', $value, ignoreNulls: $ignoreNulls);
    }

    /**
     * The value of the frame's $n-th row (1-based), NULL if there are fewer.
     *
     * @template T of AbstractType
     * @param T $value
     * @return T
     */
    public function nthValue(AbstractType $value, int $n, bool $ignoreNulls = false): AbstractType
    {
        if ($n < 1) {
            throw new InvalidArgumentException('NTH_VALUE counts from 1.');
        }

        return new ($value::class)(new WindowFunction('NTH_VALUE', $this, $value->expression->sqlType(), [$value->expression], [$n], ignoreNulls: $ignoreNulls));
    }

    /** COUNT over the frame: rows, or non-NULL values; with $filter — only those where it holds, as in sum() and the others. */
    public function count(?AbstractType $value = null, ?BooleanType $filter = null): NumericType
    {
        return new NumericType(new WindowFunction('COUNT', $this, SqlType::Integer, $value === null ? [] : [$value->expression], filter: $filter?->expression));
    }

    public function sum(NumericType $value, ?BooleanType $filter = null): NumericType
    {
        return new NumericType(new WindowFunction('SUM', $this, SqlType::Numeric, [$value->expression], filter: $filter?->expression));
    }

    public function avg(NumericType $value, ?BooleanType $filter = null): NumericType
    {
        return new NumericType(new WindowFunction('AVG', $this, SqlType::Numeric, [$value->expression], filter: $filter?->expression));
    }

    /**
     * @template T of AbstractType
     * @param T $value
     * @return T
     */
    public function min(AbstractType $value, ?BooleanType $filter = null): AbstractType
    {
        return $this->same('MIN', $value, $filter);
    }

    /**
     * @template T of AbstractType
     * @param T $value
     * @return T
     */
    public function max(AbstractType $value, ?BooleanType $filter = null): AbstractType
    {
        return $this->same('MAX', $value, $filter);
    }

    public function identity(): string
    {
        return '#' . spl_object_id($this->context) . '(' . implode(', ', array_map(
            static fn (Expression $e): string => (string) $e->identity(),
            $this->partition,
        )) . '; ' . implode(', ', array_map(
            static fn (Order $o): string => $o->identity(),
            $this->order,
        )) . '; ' . ($this->frame?->identity() ?? '') . ')';
    }

    private function framed(Frame $frame): self
    {
        return new self($this->context, $this->partition, $this->order, $frame);
    }

    /**
     * @template T of AbstractType
     * @param T $value
     * @return T
     */
    private function same(string $name, AbstractType $value, ?BooleanType $filter = null, bool $ignoreNulls = false): AbstractType
    {
        return new ($value::class)(new WindowFunction($name, $this, $value->expression->sqlType(), [$value->expression], filter: $filter?->expression, ignoreNulls: $ignoreNulls));
    }

    /**
     * @template T of AbstractType
     * @param T $value
     * @return T
     */
    private function shifted(string $name, AbstractType $value, int $offset, int|float|string|bool|null $default, bool $ignoreNulls): AbstractType
    {
        if ($offset < 0) {
            throw new InvalidArgumentException(sprintf('%s takes a non-negative offset; the other direction is %s.', $name, $name === 'LAG' ? 'LEAD' : 'LAG'));
        }

        return new ($value::class)(new WindowFunction(
            $name,
            $this,
            $value->expression->sqlType(),
            [$value->expression],
            [$offset],
            $default === null ? null : new Literal($default),
            ignoreNulls: $ignoreNulls,
        ));
    }
}
