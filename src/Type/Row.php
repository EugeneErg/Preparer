<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use Closure;
use DateTimeInterface;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\AllOf;
use EugeneErg\Preparer\Expression\Function\AnyOf;
use EugeneErg\Preparer\Expression\Function\RowOrder;
use EugeneErg\Preparer\Expression\Function\RowValue;
use EugeneErg\Preparer\Expression\InQuery;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Query\Selection;
use InvalidArgumentException;

/**
 * Several values compared as one: (a, b). Made by Sql::row(); the other side is a row or a list of as many values.
 *
 *     Sql::row($o->user_id, $o->total)->in([1, 10], [2, 5])
 *     Sql::row($o->created_at, $o->id)->greater([$date, $id])      // the next page
 *
 * @phpstan-type Side self|list<AbstractType|int|float|string|bool|DateTimeInterface>
 */
final readonly class Row
{
    /** @var non-empty-list<AbstractType> */
    public array $values;

    public function __construct(AbstractType ...$values)
    {
        $values = array_values($values);

        if (count($values) < 2) {
            throw new InvalidArgumentException('A row has two values or more: one is compared by itself.');
        }

        $this->values = $values;
    }

    /** @param Side $other */
    public function equals(self|array $other): BooleanType
    {
        return new BooleanType(new AllOf(...$this->pairs($other, static fn (AbstractType $a, $b): BooleanType => $a->equals($b))));
    }

    /** @param Side $other */
    public function notEquals(self|array $other): BooleanType
    {
        return new BooleanType(new AnyOf(...$this->pairs($other, static fn (AbstractType $a, $b): BooleanType => $a->notEquals($b))));
    }

    /**
     * Equal, with NULL as a value: never unknown.
     *
     * @param Side $other
     */
    public function same(self|array $other): BooleanType
    {
        return new BooleanType(new AllOf(...$this->pairs($other, static fn (AbstractType $a, $b): BooleanType => $a->same($b))));
    }

    /** @param Side $other */
    public function less(self|array $other): BooleanType
    {
        return $this->ordered($other, 'less');
    }

    /** @param Side $other */
    public function lessOrEquals(self|array $other): BooleanType
    {
        return $this->ordered($other, 'lessOrEquals');
    }

    /** @param Side $other */
    public function greater(self|array $other): BooleanType
    {
        return $this->ordered($other, 'greater');
    }

    /** @param Side $other */
    public function greaterOrEquals(self|array $other): BooleanType
    {
        return $this->ordered($other, 'greaterOrEquals');
    }

    /**
     * One of these rows, or a row of a query that selects as many columns. FALSE when there are no rows.
     *
     * @param Side|Selection ...$rows
     */
    public function in(self|array|Selection ...$rows): BooleanType
    {
        $rows = array_values($rows);

        if ($rows === []) {
            return new BooleanType(new Literal(false));
        }

        if (count($rows) === 1 && $rows[0] instanceof Selection) {
            return new BooleanType(new InQuery(new RowValue(...array_map(static fn (AbstractType $v): Expression => $v->expression, $this->values)), $rows[0]->query));
        }

        $equals = array_map(fn (self|array|Selection $row): Expression => $row instanceof Selection
            ? throw new InvalidArgumentException('IN takes either one query or values.')
            : $this->equals($row)->expression, $rows);

        return new BooleanType(count($equals) === 1 ? $equals[0] : new AnyOf(...$equals));
    }

    /** @param Side $other */
    private function ordered(self|array $other, string $method): BooleanType
    {
        return new BooleanType(RowOrder::of(...$this->pairs($other, static fn (AbstractType $a, $b): BooleanType => method_exists($a, $method)
            ? $a->{$method}($b)
            : throw new InvalidArgumentException('(a, b) is ordered by numbers, texts and dates: compare the rest one by one.'))));
    }

    /**
     * @param Side $other
     * @param Closure(AbstractType, AbstractType|int|float|string|bool|DateTimeInterface): BooleanType $compare
     * @return non-empty-list<Expression>
     */
    private function pairs(self|array $other, Closure $compare): array
    {
        $others = $other instanceof self ? $other->values : $other;

        if (count($others) !== count($this->values)) {
            throw new InvalidArgumentException(sprintf('A row of %d values is compared with one of %d.', count($this->values), count($others)));
        }

        return array_map(static fn (AbstractType $a, $b): Expression => $compare($a, $b)->expression, $this->values, $others);
    }
}
