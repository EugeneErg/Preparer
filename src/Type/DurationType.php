<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use DateInterval;
use DateTimeInterface;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\Divide;
use EugeneErg\Preparer\Expression\Function\Equals;
use EugeneErg\Preparer\Expression\Function\Greater;
use EugeneErg\Preparer\Expression\Function\GreaterOrEquals;
use EugeneErg\Preparer\Expression\Function\Less;
use EugeneErg\Preparer\Expression\Function\LessOrEquals;
use EugeneErg\Preparer\Expression\Function\Minus;
use EugeneErg\Preparer\Expression\Function\NotEquals;
use EugeneErg\Preparer\Expression\Function\Plus;
use EugeneErg\Preparer\Expression\Function\Times;
use EugeneErg\Preparer\Expression\Literal;
use InvalidArgumentException;

/**
 * An interval to the microsecond, the standard's DAY TO SECOND (a day is 24 hours): a number of
 * microseconds in queries, a DateInterval of d, h, i, s, f in PHP. Exact: added to a date and taken
 * away again, it gives the same date.
 */
final readonly class DurationType extends AbstractType
{
    /**
     * Of the same family: the sum; with the other family or a mixed interval: a mixed interval (docs/intervals.md).
     *
     * @return ($value is self ? self : ($value is MonthsType|IntervalType ? IntervalType : self|IntervalType))
     */
    public function plus(self|MonthsType|IntervalType|DateInterval $value): self|IntervalType
    {
        return $this->sameFamily($value)
            ? new self(new Plus($this->expression, $this->operand($value)))
            : new IntervalType(new Plus(IntervalType::code($this), IntervalType::code($value)));
    }

    /** @return ($value is self ? self : ($value is MonthsType|IntervalType ? IntervalType : self|IntervalType)) */
    public function minus(self|MonthsType|IntervalType|DateInterval $value): self|IntervalType
    {
        return $this->sameFamily($value)
            ? new self(new Minus($this->expression, $this->operand($value)))
            : new IntervalType(new Minus(IntervalType::code($this), IntervalType::code($value)));
    }

    private function sameFamily(self|MonthsType|IntervalType|DateInterval $value): bool
    {
        return $value instanceof self || ($value instanceof DateInterval && (new Literal($value))->type === SqlType::Duration);
    }

    public function negate(): self
    {
        $value = $this->expression;

        return new self($value instanceof Literal && is_int($value->value) ? new Literal(-$value->value, $value->type) : new Minus(new Literal(0), $value));
    }

    /** Times a number, to the microsecond (halves away from zero). */
    public function times(NumericType|int|float $factor): self
    {
        return self::rounded(new Times(self::exact($this->expression), self::number($factor)));
    }

    /**
     * By a number, to the microsecond; by a duration: how many times it fits.
     *
     * @return ($divisor is self|DateInterval ? NumericType : self)
     */
    public function divide(self|DateInterval|NumericType|int|float $divisor): self|NumericType
    {
        if ($divisor instanceof self || $divisor instanceof DateInterval) {
            return new NumericType(new Divide(new Call(Func::Cast, SqlType::Numeric, SqlType::Numeric->value, $this->expression), $this->operand($divisor)));
        }

        return self::rounded(new Divide(self::exact($this->expression), self::number($divisor)));
    }

    /** The seconds, with their fraction. */
    public function toSeconds(): NumericType
    {
        return new NumericType(new Divide(new Call(Func::Cast, SqlType::Numeric, SqlType::Numeric->value, $this->expression), new Literal(1_000_000)));
    }

    public function equals(AbstractType|DateInterval|int|float|string|bool|DateTimeInterface|\BackedEnum $value): BooleanType
    {
        return new BooleanType(new Equals($this->expression, $this->operand($value)));
    }

    public function notEquals(AbstractType|DateInterval|int|float|string|bool|DateTimeInterface|\BackedEnum $value): BooleanType
    {
        return new BooleanType(new NotEquals($this->expression, $this->operand($value)));
    }

    public function greater(self|DateInterval $value): BooleanType
    {
        return new BooleanType(new Greater($this->expression, $this->operand($value)));
    }

    public function greaterOrEquals(self|DateInterval $value): BooleanType
    {
        return new BooleanType(new GreaterOrEquals($this->expression, $this->operand($value)));
    }

    public function less(self|DateInterval $value): BooleanType
    {
        return new BooleanType(new Less($this->expression, $this->operand($value)));
    }

    public function lessOrEquals(self|DateInterval $value): BooleanType
    {
        return new BooleanType(new LessOrEquals($this->expression, $this->operand($value)));
    }

    /** A number of seconds, with a fraction, as an interval: Sql::seconds(). */
    public static function fromNumber(NumericType|int|float $seconds): self
    {
        return match (true) {
            is_int($seconds) => new self(new Literal($seconds * 1_000_000, SqlType::Duration)),
            is_float($seconds) => new self(new Literal((int) round($seconds * 1_000_000), SqlType::Duration)),
            default => self::rounded(new Times(self::number($seconds), new Literal(1_000_000))),
        };
    }

    protected function operand(AbstractType|DateInterval|int|float|string|bool|DateTimeInterface|\BackedEnum $value): Expression
    {
        return match (true) {
            $value instanceof self => $value->expression,
            $value instanceof DateInterval => self::literal($value),
            default => throw new InvalidArgumentException('A duration goes with durations: a DurationType or a DateInterval of days and time.'),
        };
    }

    private static function literal(DateInterval $value): Literal
    {
        $literal = new Literal($value);

        return match (true) {
            $literal->type === SqlType::Duration => $literal,
            $literal->value === 0 => new Literal(0, SqlType::Duration), // no time at all is of either family
            default => throw new InvalidArgumentException(
                'A duration goes with durations: this DateInterval has years or months — a MonthsType goes with it.',
            ),
        };
    }

    private static function rounded(Expression $microseconds): self
    {
        return new self(new Call(Func::Round, SqlType::Duration, null, $microseconds));
    }

    /** As numeric (exact): a double would lose microseconds past 104 days. */
    private static function number(NumericType|int|float $value): Expression
    {
        return self::exact($value instanceof NumericType ? $value->expression : new Literal($value));
    }

    private static function exact(Expression $value): Expression
    {
        return new Call(Func::Cast, SqlType::Numeric, SqlType::Numeric->value, $value);
    }
}
