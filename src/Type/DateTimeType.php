<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use DateTimeZone;
use EugeneErg\Preparer\Expression\DateFormat;
use EugeneErg\Preparer\Expression\Function\AtTimeZone;
use EugeneErg\Preparer\Expression\Function\MomentCall;
use EugeneErg\Preparer\Expression\Moment;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Enum\TimeUnit;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Enum\Func;
use DateInterval;
use DateTimeInterface;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Minus;
use InvalidArgumentException;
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

    public function greater(self|DateTimeInterface $value): BooleanType
    {
        return new BooleanType(new Greater($this->expression, $this->operand($value)));
    }

    public function greaterOrEquals(self|DateTimeInterface $value): BooleanType
    {
        return new BooleanType(new GreaterOrEquals($this->expression, $this->operand($value)));
    }

    public function less(self|DateTimeInterface $value): BooleanType
    {
        return new BooleanType(new Less($this->expression, $this->operand($value)));
    }

    public function lessOrEquals(self|DateTimeInterface $value): BooleanType
    {
        return new BooleanType(new LessOrEquals($this->expression, $this->operand($value)));
    }

    /** The start of its $unit: truncate(TimeUnit::Month) is the first of the month, 00:00:00. Weeks start on Monday. */
    public function truncate(TimeUnit $unit): self
    {
        return new self(new Call(Func::DateTrunc, SqlType::DateTime, $unit->value, $this->expression));
    }

    /**
     * Later by $amount units, or by an interval: plus(3, TimeUnit::Day), plus($t->period), plus(new DateInterval('P1M')).
     * Months keep the day, as the standard does: a day the month lacks (January 31 + 1 month) fails instead of
     * moving, so minus() of the same gives the date back. A duration is exact, a day is 24 hours.
     */
    public function plus(NumericType|MonthsType|DurationType|IntervalType|DateInterval|int $amount, ?TimeUnit $unit = null): self
    {
        [$count, $unit] = self::interval($amount, $unit);

        return new self(new Call(Func::AddInterval, SqlType::DateTime, $unit, $this->expression, $count));
    }

    /** Earlier by $amount units or by an interval: the inverse of plus(). */
    public function minus(NumericType|MonthsType|DurationType|IntervalType|DateInterval|int $amount, ?TimeUnit $unit = null): self
    {
        [$count, $unit] = self::interval($amount, $unit);

        $negative = $count instanceof Literal && is_int($count->value) ? new Literal(-$count->value, $count->type) : new Minus(new Literal(0), $count);

        return new self(new Call(Func::AddInterval, SqlType::DateTime, $unit, $this->expression, $negative));
    }

    /**
     * This minus $other as months and time (docs/intervals.md): whole months that keep the day and do not pass
     * this, then the time left; $other->plus($this->intervalSince($other)) is this. January 31 → March 30 is
     * 0 months 58 days (no whole month from January 31 lands on a day before March 30).
     */
    public function intervalSince(self|DateTimeInterface $other): IntervalType
    {
        return new IntervalType(new Call(Func::Diff, SqlType::Interval, 'interval', $this->expression, $this->operand($other)));
    }

    /** This minus $other, exactly, as a duration: $other->plus($this->since($other)) is this. */
    public function since(self|DateTimeInterface $other): DurationType
    {
        return new DurationType(new Call(Func::Diff, SqlType::Duration, 'microsecond', $this->expression, $this->operand($other)));
    }

    /** @return array{Expression, string} the number and its unit (month, microsecond for intervals) */
    private static function interval(NumericType|MonthsType|DurationType|IntervalType|DateInterval|int $amount, ?TimeUnit $unit): array
    {
        if ($amount instanceof MonthsType || $amount instanceof DurationType || $amount instanceof IntervalType || $amount instanceof DateInterval) {
            if ($unit !== null) {
                throw new InvalidArgumentException('An interval has its own unit: plus($interval), without a TimeUnit.');
            }

            $value = $amount instanceof DateInterval ? new Literal($amount) : $amount->expression;
            $value = $value instanceof Literal && $value->type === SqlType::Interval ? IntervalType::literal($amount instanceof DateInterval ? $amount : new DateInterval('PT0S')) : $value;

            return [$value, match ($value->sqlType()) {
                SqlType::Months => 'month',
                SqlType::Interval => 'interval',
                default => 'microsecond',
            }];
        }

        return [
            $amount instanceof NumericType ? $amount->expression : new Literal($amount),
            ($unit ?? throw new InvalidArgumentException('A number of what: plus(3, TimeUnit::Day).'))->value,
        ];
    }

    /**
     * This minus $other in whole units: the most n with the date n units after $other ≤ this, where the
     * month's last day stands for a day it lacks (negative when this is earlier). January 31 → February 28 is
     * 1 month, to February 27 is 0; 13:00 → 12:00 the next day is 0 days. It counts, it does not add.
     */
    public function diff(self|DateTimeInterface $other, TimeUnit $unit): NumericType
    {
        return new NumericType(new Call(Func::Diff, SqlType::Integer, $unit->value, $this->expression, $this->operand($other)));
    }

    /**
     * Unit boundaries crossed from $other to this: January 31 → February 1 is 1 month, 23:59 → 00:01 is
     * 1 day. For reports by period; diff() is for time passed.
     */
    public function calendarDiff(self|DateTimeInterface $other, TimeUnit $unit): NumericType
    {
        $other = $other instanceof self ? $other : new self($this->operand($other));

        return $this->truncate($unit)->diff($other->truncate($unit), $unit);
    }

    /** 1 for Monday … 7 for Sunday (ISO). */
    public function dayOfWeek(): NumericType
    {
        return new NumericType(new Call(Func::DayOfWeek, SqlType::Integer, null, $this->expression));
    }

    /**
     * Of a moment (timestamptz, MySQL's TIMESTAMP) the time on the clocks of the zone; of a time without a zone — the moment
     * when the clocks there show it (docs/functions.md, Time zones).
     *
     * @param StringType|DateTimeZone|string $zone a name, 'Europe/Berlin', or an offset, '+03:00'
     */
    public function atTimeZone(StringType|DateTimeZone|string $zone): self
    {
        return new self(AtTimeZone::of($this->expression, match (true) {
            $zone instanceof StringType => $zone->expression,
            $zone instanceof DateTimeZone => $zone->getName(),
            default => $zone,
        }));
    }

    /** Its time of day: 2026-01-31 10:20:30 is 10:20:30. */
    public function time(): TimeType
    {
        return new TimeType(\EugeneErg\Preparer\Expression\Cast::of($this->expression, \EugeneErg\Preparer\Schema\ColumnType::time(6)));
    }

    /** The last day of its month, at 00:00. */
    public function lastDay(): self
    {
        return new self(new MomentCall(Func::LastDay, false, null, $this->expression));
    }

    /**
     * The beginning of the period of this length it is in: ->dateBin(new DateInterval('PT15M')) of 10:38 is 10:30. The periods
     * are counted from $from: Monday, January 1, 2001, 00:00 (UTC for a moment). A day is 24 hours; months have no one length,
     * they are ->truncate(TimeUnit::Month).
     */
    public function dateBin(DateInterval|DurationType $length, self|DateTimeInterface|null $from = null): self
    {
        $period = $length instanceof DurationType ? $length->expression : new Literal($length);

        if ($period->sqlType() !== SqlType::Duration) {
            throw new InvalidArgumentException('A period of dateBin() is of days, hours, minutes and seconds: months have no one length, take truncate(TimeUnit::Month).');
        }

        if ($period instanceof Literal && $period->value <= 0) {
            throw new InvalidArgumentException('A period of dateBin() is longer than nothing.');
        }

        $moment = Moment::known($this->expression);
        $from ??= new \DateTimeImmutable('2001-01-01 00:00:00', new DateTimeZone('UTC'));
        $from = $from instanceof self ? $from->expression : new Literal($from);

        return new self(new MomentCall(
            Func::DateBin,
            $moment === true,
            $moment === null ? null : ($moment ? 'moment' : 'clock'),
            $period,
            $this->expression,
            $moment === true && $from instanceof Literal ? $from->asMoment() : $from,
        ));
    }

    /** As a text, by the letters of DateTime::format(): 'd.m.Y H:i' (docs/functions.md, Dates as text). */
    public function format(string $format): StringType
    {
        return new StringType(new Call(Func::Format, SqlType::String, DateFormat::ofPhp($format), $this->expression));
    }

    /** 'Y-m-d H:i:s'. */
    public function toString(): StringType
    {
        return new StringType(\EugeneErg\Preparer\Expression\Cast::of($this->expression, \EugeneErg\Preparer\Schema\ColumnType::text()));
    }
}
