<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Enum\TimeUnit;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Enum\Func;
use DateTimeInterface;
use EugeneErg\Preparer\Enum\DatePart;
use EugeneErg\Preparer\Expression\Function\Extract;
use EugeneErg\Preparer\Expression\Function\Greater;
use EugeneErg\Preparer\Expression\Function\GreaterOrEquals;
use EugeneErg\Preparer\Expression\Function\Less;
use EugeneErg\Preparer\Expression\Function\LessOrEquals;

/** A date and time. PHP dates given to it are passed as 'Y-m-d H:i:s'. */
final readonly class DateTimeType extends AbstractType
{
    public function year(): NumericType
    {
        return $this->extract(DatePart::Year);
    }

    public function month(): NumericType
    {
        return $this->extract(DatePart::Month);
    }

    public function day(): NumericType
    {
        return $this->extract(DatePart::Day);
    }

    public function hour(): NumericType
    {
        return $this->extract(DatePart::Hour);
    }

    public function minute(): NumericType
    {
        return $this->extract(DatePart::Minute);
    }

    public function second(): NumericType
    {
        return $this->extract(DatePart::Second);
    }

    public function extract(DatePart $part): NumericType
    {
        return new NumericType(new Extract($part, $this->expression));
    }

    public function greater(self|DateTimeInterface|Quantifier $value): BooleanType
    {
        return new BooleanType(new Greater($this->expression, $this->operand($value)));
    }

    public function greaterOrEquals(self|DateTimeInterface|Quantifier $value): BooleanType
    {
        return new BooleanType(new GreaterOrEquals($this->expression, $this->operand($value)));
    }

    public function less(self|DateTimeInterface|Quantifier $value): BooleanType
    {
        return new BooleanType(new Less($this->expression, $this->operand($value)));
    }

    public function lessOrEquals(self|DateTimeInterface|Quantifier $value): BooleanType
    {
        return new BooleanType(new LessOrEquals($this->expression, $this->operand($value)));
    }

    /** The start of its $unit: truncate(TimeUnit::Month) is the first of the month, 00:00:00. Weeks start on Monday. */
    public function truncate(TimeUnit $unit): self
    {
        return new self(new Call(Func::DateTrunc, SqlType::DateTime, $unit->value, $this->expression));
    }

    /** Later by $amount units; a month from January 31 is the last day of February. */
    public function plus(NumericType|int $amount, TimeUnit $unit): self
    {
        return new self(new Call(Func::AddInterval, SqlType::DateTime, $unit->value, $this->expression, $amount instanceof NumericType ? $amount->expression : new Literal($amount)));
    }

    public function minus(NumericType|int $amount, TimeUnit $unit): self
    {
        return $this->plus($amount instanceof NumericType ? (new NumericType(new Literal(0)))->minus($amount) : -$amount, $unit);
    }

    /**
     * This minus $other, in whole $units: Day counts calendar days (dates only); Second, Minute, Hour and
     * Week count elapsed time, cut toward zero. Months and years are not counted alike by the databases.
     */
    public function diff(self|DateTimeInterface $other, TimeUnit $unit): NumericType
    {
        if (!in_array($unit, [TimeUnit::Second, TimeUnit::Minute, TimeUnit::Hour, TimeUnit::Day, TimeUnit::Week], true)) {
            throw new \InvalidArgumentException('diff() counts seconds, minutes, hours, days or weeks.');
        }

        return new NumericType(new Call(Func::Diff, SqlType::Integer, $unit->value, $this->expression, $this->operand($other)));
    }

    /** 1 for Monday … 7 for Sunday (ISO). */
    public function dayOfWeek(): NumericType
    {
        return new NumericType(new Call(Func::DayOfWeek, SqlType::Integer, null, $this->expression));
    }

    /** 'Y-m-d H:i:s'. */
    public function toString(): StringType
    {
        return new StringType(new Call(Func::Cast, SqlType::String, SqlType::String->value, $this->expression));
    }
}
