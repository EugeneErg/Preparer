<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use DateInterval;
use DateTimeInterface;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Query\Span;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\DateTimeType;
use EugeneErg\Preparer\Type\NumericType;
use InvalidArgumentException;

/**
 * GENERATE_SERIES: a row for each number, or each date, from one to another, both ends taken. No rows when an end is NULL
 * or the other end is not on the way.
 *
 *     $day = Series::dates($from, $to, new DateInterval('P1D'));
 *     $q->from($day)->from($orders, $orders->day->equals($day->value()), JoinType::Left)->groupBy($day->value());
 *     new SelectQuery(['day' => $day->value(), 'n' => $q->count($orders->id)], $q);
 *
 * The ends may be values of the sources before it: a series for each of their rows.
 *
 * @template T of AbstractType = AbstractType
 */
final readonly class Series implements Source, ReadsBeside
{
    /** @param int|Span $step of numbers — a number, of dates — a time */
    private function __construct(public Expression $from, public Expression $to, public int|Span $step, public string $name = 'value')
    {
        if ($step === 0 || $step instanceof Span && $step->sign() === 0) {
            throw new InvalidArgumentException('A series does not go on by a step of 0.');
        }

        if ($step instanceof Span && $step->months !== 0 && $step->microseconds !== 0) {
            throw new InvalidArgumentException('A step of a series is of months or of time, not of both.');
        }
    }

    /**
     * Whole numbers: Series::numbers(1, 10), Series::numbers(10, 0, -2).
     *
     * @return self<NumericType>
     */
    public static function numbers(NumericType|int $from, NumericType|int $to, int $step = 1): self
    {
        /** @var self<NumericType> */
        return new self(self::end($from), self::end($to), $step);
    }

    /**
     * Dates: Series::dates($from, $to, new DateInterval('P1D')). Counted from the first: a month's day it lacks fails, as
     * plus() does (docs/functions.md); a negative step goes back.
     *
     * @return self<DateTimeType>
     */
    public static function dates(DateTimeType|DateTimeInterface $from, DateTimeType|DateTimeInterface $to, DateInterval $step): self
    {
        /** @var self<DateTimeType> */
        return new self(self::end($from), self::end($to), Span::of($step));
    }

    /** @return self<T> the same with its column of this name */
    public function named(string $name): self
    {
        /** @var self<T> */
        return new self($this->from, $this->to, $this->step, $name);
    }

    /** @return T */
    public function value(): AbstractType
    {
        /** @var T */
        return AbstractType::of(new Field($this, $this->name, $this->step instanceof Span ? SqlType::DateTime : SqlType::Integer));
    }

    public function reads(): array
    {
        return [$this->from, $this->to];
    }

    private static function end(AbstractType|DateTimeInterface|int $value): Expression
    {
        return ($value instanceof AbstractType ? $value : AbstractType::ofValue($value))->expression;
    }
}
