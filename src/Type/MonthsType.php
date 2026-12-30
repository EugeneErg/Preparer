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
 * An interval of whole months, the standard's YEAR TO MONTH: a number of months in queries, a DateInterval
 * of y and m in PHP. Compared, added, multiplied as months; a fraction of a month is no month — it fails.
 */
final readonly class MonthsType extends AbstractType
{
    /**
     * Of the same family: the sum; with the other family or a mixed interval: a mixed interval (docs/intervals.md).
     *
     * @return ($value is self ? self : ($value is DurationType|IntervalType ? IntervalType : self|IntervalType))
     */
    public function plus(self|DurationType|IntervalType|DateInterval $value): self|IntervalType
    {
        return $this->sameFamily($value)
            ? new self(new Plus($this->expression, $this->operand($value)))
            : new IntervalType(new Plus(IntervalType::code($this), IntervalType::code($value)));
    }

    /** @return ($value is self ? self : ($value is DurationType|IntervalType ? IntervalType : self|IntervalType)) */
    public function minus(self|DurationType|IntervalType|DateInterval $value): self|IntervalType
    {
        return $this->sameFamily($value)
            ? new self(new Minus($this->expression, $this->operand($value)))
            : new IntervalType(new Minus(IntervalType::code($this), IntervalType::code($value)));
    }

    private function sameFamily(self|DurationType|IntervalType|DateInterval $value): bool
    {
        return $value instanceof self || ($value instanceof DateInterval && (new Literal($value))->type === SqlType::Months);
    }

    public function negate(): self
    {
        $value = $this->expression;

        return new self($value instanceof Literal && is_int($value->value) ? new Literal(-$value->value, $value->type) : new Minus(new Literal(0), $value));
    }

    /** Times a whole number; a fraction of a month fails. */
    public function times(NumericType|int $factor): self
    {
        return new self(new Times($this->expression, self::whole($factor)));
    }

    /**
     * By a whole number, when it divides the months: 6 months / 4 fails; by months: how many times they fit.
     *
     * @return ($divisor is self|DateInterval ? NumericType : self)
     */
    public function divide(self|DateInterval|NumericType|int $divisor): self|NumericType
    {
        if ($divisor instanceof self || $divisor instanceof DateInterval) {
            return new NumericType(new Divide($this->expression, $this->operand($divisor)));
        }

        $quotient = new Divide($this->expression, $divisor instanceof NumericType ? $divisor->expression : new Literal($divisor));

        return new self(new Call(Func::Whole, SqlType::Months, null, $quotient));
    }

    /** The number of months. */
    public function toMonths(): NumericType
    {
        return new NumericType(new Call(Func::Cast, SqlType::Integer, SqlType::Integer->value, $this->expression));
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

    /** A number of months as an interval: Sql::months(). */
    public static function fromNumber(NumericType|int $months): self
    {
        return new self($months instanceof NumericType ? new Call(Func::Whole, SqlType::Months, null, $months->expression) : new Literal($months, SqlType::Months));
    }

    protected function operand(AbstractType|DateInterval|int|float|string|bool|DateTimeInterface|\BackedEnum $value): Expression
    {
        return match (true) {
            $value instanceof self => $value->expression,
            $value instanceof DateInterval => self::literal($value),
            default => throw new InvalidArgumentException('Months go with months: a MonthsType or a DateInterval of years and months.'),
        };
    }

    private static function literal(DateInterval $value): Literal
    {
        $literal = new Literal($value);

        return match (true) {
            $literal->type === SqlType::Months => $literal,
            $literal->value === 0 => new Literal(0, SqlType::Months), // no time at all is of either family
            default => throw new InvalidArgumentException('Months go with months: this DateInterval has days or time — a DurationType goes with it.'),
        };
    }

    private static function whole(NumericType|int $factor): Expression
    {
        return match (true) {
            !$factor instanceof NumericType => new Literal($factor),
            $factor->expression instanceof Literal && is_int($factor->expression->value) => $factor->expression,
            default => new Call(Func::Whole, SqlType::Integer, null, $factor->expression),
        };
    }
}
