<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use DateInterval;
use DateTimeInterface;
use EugeneErg\Preparer\Enum\DatePart;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Enum\TimeUnit;
use EugeneErg\Preparer\Expression\DateFormat;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\Extract;
use EugeneErg\Preparer\Expression\Function\Greater;
use EugeneErg\Preparer\Expression\Function\GreaterOrEquals;
use EugeneErg\Preparer\Expression\Function\Less;
use EugeneErg\Preparer\Expression\Function\LessOrEquals;
use EugeneErg\Preparer\Expression\Function\Minus;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Schema\ColumnType;
use InvalidArgumentException;

/**
 * A time of day, by the clock: 00:00:00 to 24:00:00 (docs/functions.md, Times of day). In PHP it is a text, '10:30' or
 * '10:30:00.5'; a date given to it is the time on its own clock.
 */
final readonly class TimeType extends AbstractType
{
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

    /** Its hour, minute, second or microsecond: a time has no other parts. */
    public function extract(DatePart $part): NumericType
    {
        return new NumericType(new Extract($part, $this->expression));
    }

    public function greater(self|DateTimeInterface|string $value): BooleanType
    {
        return new BooleanType(new Greater($this->expression, $this->operand($value)));
    }

    public function greaterOrEquals(self|DateTimeInterface|string $value): BooleanType
    {
        return new BooleanType(new GreaterOrEquals($this->expression, $this->operand($value)));
    }

    public function less(self|DateTimeInterface|string $value): BooleanType
    {
        return new BooleanType(new Less($this->expression, $this->operand($value)));
    }

    public function lessOrEquals(self|DateTimeInterface|string $value): BooleanType
    {
        return new BooleanType(new LessOrEquals($this->expression, $this->operand($value)));
    }

    /** Later by hours, minutes or seconds, on around the clock: 23:30 and an hour is 00:30. */
    public function plus(NumericType|DurationType|DateInterval|int $amount, ?TimeUnit $unit = null): self
    {
        [$count, $unit] = self::length($amount, $unit);

        return new self(new Call(Func::AddTime, SqlType::Time, $unit, $this->expression, $count));
    }

    /** Earlier, back around the clock: 00:30 without an hour is 23:30. */
    public function minus(NumericType|DurationType|DateInterval|int $amount, ?TimeUnit $unit = null): self
    {
        [$count, $unit] = self::length($amount, $unit);
        $negative = $count instanceof Literal && is_int($count->value) ? new Literal(-$count->value, $count->type) : new Minus(new Literal(0), $count);

        return new self(new Call(Func::AddTime, SqlType::Time, $unit, $this->expression, $negative));
    }

    /** This minus $other within one day: 10:00 since 09:30 is half an hour, 01:00 since 23:00 is 22 hours less than nothing. */
    public function since(self|DateTimeInterface|string $other): DurationType
    {
        return new DurationType(new Call(Func::TimeDiff, SqlType::Duration, null, $this->expression, $this->operand($other)));
    }

    /** As a text, by the letters of DateTime::format(): 'H:i' (docs/functions.md, Dates as text). */
    public function format(string $format): StringType
    {
        return new StringType(new Call(Func::Format, SqlType::String, DateFormat::ofTime(DateFormat::ofPhp($format)), $this->expression));
    }

    /** 'H:i:s'. */
    public function toString(): StringType
    {
        return new StringType(\EugeneErg\Preparer\Expression\Cast::of($this->expression, ColumnType::text()));
    }

    /**
     * '9:30', '09:30:00.5' as the databases write it, 09:30:00.5.
     *
     * @internal
     */
    public static function text(string $value): string
    {
        if (!self::isText($value)) {
            throw new InvalidArgumentException(sprintf("A time of day is written '10:30', '10:30:00' or '10:30:00.5', up to '24:00', not '%s'.", $value));
        }

        [$whole, $fraction] = [...explode('.', trim($value)), ''];
        [$hour, $minute, $second] = [...explode(':', $whole), '00'];
        $fraction = rtrim($fraction, '0');

        return sprintf('%02d:%s:%s', (int) $hour, $minute, $second) . ($fraction === '' ? '' : '.' . $fraction);
    }

    /** @internal */
    public static function isText(string $value): bool
    {
        return preg_match('/^(([01]?\d|2[0-3]):[0-5]\d(:[0-5]\d(\.\d{1,6})?)?|24:00(:00(\.0{1,6})?)?)$/D', trim($value)) === 1;
    }

    protected function operand(AbstractType|int|float|string|bool|DateTimeInterface|\BackedEnum $value): Expression
    {
        return match (true) {
            $value instanceof AbstractType => $value->expression,
            $value instanceof DateTimeInterface => new Literal(self::text($value->format('H:i:s.u')), SqlType::Time, written: 'time'),
            is_string($value) => new Literal(self::text($value), SqlType::Time, written: 'time'),
            default => throw new InvalidArgumentException("A time of day goes with times: '10:30', a DateTimeInterface or a TimeType."),
        };
    }

    /** @return array{Expression, string} */
    private static function length(NumericType|DurationType|DateInterval|int $amount, ?TimeUnit $unit): array
    {
        if ($amount instanceof DurationType || $amount instanceof DateInterval) {
            $value = $amount instanceof DateInterval ? new Literal($amount) : $amount->expression;

            return match (true) {
                $unit !== null => throw new InvalidArgumentException('An interval has its own unit: plus($interval), without a TimeUnit.'),
                $value->sqlType() !== SqlType::Duration && !($value instanceof Literal && $value->value === 0) => throw new InvalidArgumentException('A time of day has no months: it is moved by hours, minutes and seconds.'),
                default => [$value, 'microsecond'],
            };
        }

        return match ($unit) {
            TimeUnit::Hour, TimeUnit::Minute, TimeUnit::Second => [$amount instanceof NumericType ? $amount->expression : new Literal($amount), $unit->value],
            null => throw new InvalidArgumentException('A number of what: plus(2, TimeUnit::Hour).'),
            default => throw new InvalidArgumentException('A time of day is moved by hours, minutes and seconds.'),
        };
    }
}
