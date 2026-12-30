<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Expression\Bits;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Number;
use InvalidArgumentException;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Expression\Function\Divide;
use EugeneErg\Preparer\Expression\Function\Greater;
use EugeneErg\Preparer\Expression\Function\GreaterOrEquals;
use EugeneErg\Preparer\Expression\Function\Less;
use EugeneErg\Preparer\Expression\Function\LessOrEquals;
use EugeneErg\Preparer\Expression\Function\Minus;
use EugeneErg\Preparer\Expression\Function\Plus;
use EugeneErg\Preparer\Expression\Function\Times;

/** A number. One of PHP, or its text when a float would lose digits of it: $o->total->greater('12345678901234567.02'). */
final readonly class NumericType extends AbstractType
{
    public function plus(self|int|float|string $value): self
    {
        return new self(new Plus($this->expression, $this->operand($value)));
    }

    public function minus(self|int|float|string $value): self
    {
        return new self(new Minus($this->expression, $this->operand($value)));
    }

    public function times(self|int|float|string $value): self
    {
        return new self(new Times($this->expression, $this->operand($value)));
    }

    public function divide(self|int|float|string $value): self
    {
        return new self(new Divide($this->expression, $this->operand($value)));
    }

    public function greater(self|int|float|string $value): BooleanType
    {
        return new BooleanType(new Greater($this->expression, $this->operand($value)));
    }

    public function greaterOrEquals(self|int|float|string $value): BooleanType
    {
        return new BooleanType(new GreaterOrEquals($this->expression, $this->operand($value)));
    }

    public function less(self|int|float|string $value): BooleanType
    {
        return new BooleanType(new Less($this->expression, $this->operand($value)));
    }

    public function lessOrEquals(self|int|float|string $value): BooleanType
    {
        return new BooleanType(new LessOrEquals($this->expression, $this->operand($value)));
    }

    /** Halves away from zero; to $digits after the point (negative: before it). */
    public function round(?int $digits = null): self
    {
        return new self($digits === null
            ? new Call(Func::Round, SqlType::Numeric, null, $this->expression)
            : new Call(Func::Round, SqlType::Numeric, null, $this->expression, new Literal($digits)));
    }

    public function abs(): self
    {
        return new self(new Call(Func::Abs, $this->expression->sqlType(), null, $this->expression));
    }

    /** Down; to $digits after the point (negative: before it). */
    public function floor(int $digits = 0): self
    {
        return $this->cut(Func::Floor, $digits);
    }

    /** Up; to $digits after the point (negative: before it). */
    public function ceil(int $digits = 0): self
    {
        return $this->cut(Func::Ceil, $digits);
    }

    /** Towards zero: the digits past $digits are dropped (negative: before the point). */
    public function truncate(int $digits = 0): self
    {
        return $this->cut(Func::Truncate, $digits);
    }

    /** The remainder, with the sign of this value. */
    public function mod(self|int $divisor): self
    {
        return new self(new Call(Func::Mod, SqlType::Numeric, null, $this->expression, $this->operand($divisor)));
    }

    public function power(self|int|float|string $exponent): self
    {
        return new self(new Call(Func::Power, SqlType::Float, null, $this->expression, $this->operand($exponent)));
    }

    public function sqrt(): self
    {
        return new self(new Call(Func::Sqrt, SqlType::Float, null, $this->expression));
    }

    /** Of a degree from 2: root(3) of 8 is 2, of -8 is -2; an even one of a negative number fails. */
    public function root(int $degree): self
    {
        return match (true) {
            $degree < 2 => throw new InvalidArgumentException('The degree of a root is from 2.'),
            $degree === 2 => $this->sqrt(),
            default => $this->float(Func::Root, (string) $degree),
        };
    }

    /** e to this power. */
    public function exp(): self
    {
        return $this->float(Func::Exp);
    }

    /** The natural logarithm; of 0 and less fails, as log() does. */
    public function ln(): self
    {
        return $this->float(Func::Ln);
    }

    public function log(self|int|float|string $base): self
    {
        return new self(new Call(Func::Log, SqlType::Float, null, $this->operand($base), $this->expression));
    }

    /** This number is an angle in degrees: $lat->degrees()->sin(). */
    public function degrees(): Angle
    {
        return new Angle($this->expression, true);
    }

    /** This number is an angle in radians. */
    public function radians(): Angle
    {
        return new Angle($this->expression, false);
    }

    /** The angle whose sine this is: from -90 to 90 degrees; of what is not between -1 and 1 fails. */
    public function asin(): Angle
    {
        return new Angle($this->float(Func::Asin)->expression, false);
    }

    /** The angle whose cosine this is: from 0 to 180 degrees; of what is not between -1 and 1 fails. */
    public function acos(): Angle
    {
        return new Angle($this->float(Func::Acos)->expression, false);
    }

    /** The angle whose tangent this is: from -90 to 90 degrees. */
    public function atan(): Angle
    {
        return new Angle($this->float(Func::Atan)->expression, false);
    }

    /** The direction to the point ($x, this): from -180 to 180 degrees. */
    public function atan2(self|int|float|string $x): Angle
    {
        return new Angle(new Call(Func::Atan2, SqlType::Float, null, $this->expression, $this->operand($x)), false);
    }

    /** -1, 0 or 1. */
    public function sign(): self
    {
        return new self(new Call(Func::Sign, SqlType::Integer, null, $this->expression));
    }

    /**
     * Into which of $count equal parts from $low to $high it falls: 45 ->widthBucket(0, 100, 5) is 3. Below $low it is 0, from
     * $high on $count + 1; the ends may go down, from 100 to 0.
     */
    public function widthBucket(self|int|float|string $low, self|int|float|string $high, self|int $count): self
    {
        if (is_int($count) && $count < 1) {
            throw new \InvalidArgumentException(sprintf('There is at least one part, not %d.', $count));
        }

        return new self(new Call(Func::WidthBucket, SqlType::Integer, null, $this->expression, $this->operand($low), $this->operand($high), $count instanceof self ? self::whole($count->expression) : new Literal($count)));
    }

    /** The greatest number both are divided by: 12 and 18 — 6. */
    public function gcd(self|int $other): self
    {
        return $this->ofWhole(Func::Gcd, SqlType::Integer, $other);
    }

    /** The least number divided by both: 4 and 6 — 12. */
    public function lcm(self|int $other): self
    {
        return $this->ofWhole(Func::Lcm, SqlType::Integer, $other);
    }

    /** 5 is 1 · 2 · 3 · 4 · 5, 120; of a number below 0 it fails, in MySQL above 50 too. */
    public function factorial(): self
    {
        return $this->ofWhole(Func::Factorial, SqlType::Numeric);
    }

    /** In hex, small letters: 255 is ff; of a number below 0 its 64 bits. */
    public function toHex(): StringType
    {
        return new StringType(new Call(Func::ToHex, SqlType::String, null, self::whole($this->expression)));
    }

    /** How many of the 64 bits are set. */
    public function bitCount(): self
    {
        return $this->ofWhole(Func::BitCount, SqlType::Integer);
    }

    private function ofWhole(Func $function, SqlType $type, self|int ...$others): self
    {
        return new self(new Call($function, $type, null, self::whole($this->expression), ...array_map(
            static fn (self|int $n): Expression => $n instanceof self ? self::whole($n->expression) : new Literal($n),
            array_values($others),
        )));
    }

    private static function whole(Expression $value): Expression
    {
        return in_array($value->sqlType(), [SqlType::Integer, SqlType::Unknown], true)
            ? $value
            : throw new \InvalidArgumentException('It is of whole numbers: make it one first, ->toInteger(), CAST(x AS integer).');
    }

    /** The bits both have: flags & 4. Whole numbers only, 64 bits (docs/functions.md, Bits). */
    public function bitAnd(self|int $value): self
    {
        return new self(Bits::of(Func::BitAnd, $this->expression, $this->operand($value)));
    }

    /** The bits either has: flags | 4. */
    public function bitOr(self|int $value): self
    {
        return new self(Bits::of(Func::BitOr, $this->expression, $this->operand($value)));
    }

    /** The bits only one of them has: flags # 4. */
    public function bitXor(self|int $value): self
    {
        return new self(Bits::of(Func::BitXor, $this->expression, $this->operand($value)));
    }

    /** Every bit the other way round: ~flags; of 5 it is -6. */
    public function bitNot(): self
    {
        return new self(Bits::of(Func::BitNot, $this->expression));
    }

    /** flags << 2: to the left, from 0 to 63 bits; what does not fit into 64 is lost. */
    public function shiftLeft(self|int $bits): self
    {
        return new self(Bits::of(Func::ShiftLeft, $this->expression, $this->operand($bits)));
    }

    /** flags >> 2: to the right, from 0 to 63 bits; the sign is kept, -8 by 1 is -4. */
    public function shiftRight(self|int $bits): self
    {
        return new self(Bits::of(Func::ShiftRight, $this->expression, $this->operand($bits)));
    }

    /** Not zero. */
    public function toBoolean(): BooleanType
    {
        return new BooleanType(\EugeneErg\Preparer\Expression\Cast::of($this->expression, \EugeneErg\Preparer\Schema\ColumnType::boolean()));
    }

    /** Whole: a fraction is rounded, halves away from zero. */
    public function toInteger(): self
    {
        return new self(\EugeneErg\Preparer\Expression\Cast::of($this->expression, \EugeneErg\Preparer\Schema\ColumnType::integer()));
    }

    /** So many seconds after 1970-01-01 00:00 UTC as a moment; ->extract(DatePart::Epoch) the other way. */
    public function toTimestamp(): DateTimeType
    {
        return new DateTimeType(new \EugeneErg\Preparer\Expression\Function\MomentCall(Func::ToTimestamp, true, null, $this->expression));
    }

    public function toString(): StringType
    {
        return new StringType(\EugeneErg\Preparer\Expression\Cast::of($this->expression, \EugeneErg\Preparer\Schema\ColumnType::text()));
    }

    private function cut(Func $function, int $digits): self
    {
        return new self(self::cutting($function, $this->expression, $digits));
    }

    /** @internal */
    public static function cutting(Func $function, Expression $value, int $digits): Call
    {
        return abs($digits) <= 30 ? new Call($function, SqlType::Numeric, (string) $digits, $value) : throw new InvalidArgumentException('Digits are up to 30, after the point or before it.');
    }

    protected function operand(AbstractType|int|float|string|bool|\DateTimeInterface|\BackedEnum $value): Expression
    {
        return Number::beside(parent::operand($value), $this->expression);
    }

    private function float(Func $function, ?string $option = null): self
    {
        return new self(new Call($function, SqlType::Float, $option, $this->expression));
    }
}
