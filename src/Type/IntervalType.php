<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use DateInterval;
use DateTimeInterface;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\Equals;
use EugeneErg\Preparer\Expression\Function\Minus;
use EugeneErg\Preparer\Expression\Function\NotEquals;
use EugeneErg\Preparer\Expression\Function\Plus;
use EugeneErg\Preparer\Expression\Function\Times;
use EugeneErg\Preparer\Expression\Literal;
use InvalidArgumentException;

/**
 * Months and time at once (docs/intervals.md): a DateInterval of any fields in PHP. Added to a date months
 * first going forward and time first going back, so it can always be taken back. Added, negated, multiplied
 * by whole numbers by its parts; equal when both parts are; greater or less when so after any date — NULL
 * when it depends on the date (1 month and 30 days).
 */
final readonly class IntervalType extends AbstractType
{
    public function plus(self|MonthsType|DurationType|DateInterval $value): self
    {
        return new self(new Plus($this->expression, self::code($value)));
    }

    public function minus(self|MonthsType|DurationType|DateInterval $value): self
    {
        return new self(new Minus($this->expression, self::code($value)));
    }

    public function negate(): self
    {
        return new self(new Minus(new Literal(0), $this->expression));
    }

    /** Times a whole number, both parts. */
    public function times(NumericType|int $factor): self
    {
        return new self(new Times($this->expression, $factor instanceof NumericType
            ? new Call(Func::Whole, SqlType::Integer, null, $factor->expression)
            : new Literal($factor)));
    }

    /** The months part. */
    public function months(): MonthsType
    {
        return new MonthsType(new Call(Func::IntervalMonths, SqlType::Months, null, $this->expression));
    }

    /** The time part. */
    public function time(): DurationType
    {
        return new DurationType(new Call(Func::IntervalTime, SqlType::Duration, null, $this->expression));
    }

    public function equals(AbstractType|DateInterval|int|float|string|bool|DateTimeInterface|\BackedEnum $value): BooleanType
    {
        return new BooleanType(new Equals($this->expression, $this->operand($value)));
    }

    public function notEquals(AbstractType|DateInterval|int|float|string|bool|DateTimeInterface|\BackedEnum $value): BooleanType
    {
        return new BooleanType(new NotEquals($this->expression, $this->operand($value)));
    }

    /** Longer after any date: TRUE; after none: FALSE; it depends: NULL. */
    public function greater(self|MonthsType|DurationType|DateInterval $value): BooleanType
    {
        return $this->compare('>', $value);
    }

    public function greaterOrEquals(self|MonthsType|DurationType|DateInterval $value): BooleanType
    {
        return $this->compare('>=', $value);
    }

    public function less(self|MonthsType|DurationType|DateInterval $value): BooleanType
    {
        return $this->compare('<', $value);
    }

    public function lessOrEquals(self|MonthsType|DurationType|DateInterval $value): BooleanType
    {
        return $this->compare('<=', $value);
    }

    /** Any interval as this one's number: months · 10²⁰ + microseconds. */
    public static function code(self|MonthsType|DurationType|DateInterval $value): Expression
    {
        return match (true) {
            $value instanceof self => $value->expression,
            $value instanceof MonthsType => new Call(Func::IntervalOf, SqlType::Interval, 'months', $value->expression),
            $value instanceof DurationType => new Call(Func::IntervalOf, SqlType::Interval, 'time', $value->expression),
            default => self::literal($value),
        };
    }

    /** A DateInterval as a number of its family's form; a mixed one as this one's, cast so no driver reads it as a float. */
    public static function literal(DateInterval $value): Expression
    {
        $literal = new Literal($value);

        return match ($literal->type) {
            SqlType::Interval => new Call(Func::Cast, SqlType::Interval, SqlType::Interval->value, $literal),
            SqlType::Months => new Call(Func::IntervalOf, SqlType::Interval, 'months', $literal),
            default => new Call(Func::IntervalOf, SqlType::Interval, 'time', $literal),
        };
    }

    protected function operand(AbstractType|DateInterval|int|float|string|bool|DateTimeInterface|\BackedEnum $value): Expression
    {
        return $value instanceof self || $value instanceof MonthsType || $value instanceof DurationType || $value instanceof DateInterval
            ? self::code($value)
            : throw new InvalidArgumentException('An interval goes with intervals: an IntervalType, MonthsType, DurationType or a DateInterval.');
    }

    private function compare(string $op, self|MonthsType|DurationType|DateInterval $value): BooleanType
    {
        return new BooleanType(new Call(Func::IntervalCompare, SqlType::Boolean, $op, $this->expression, self::code($value)));
    }
}
