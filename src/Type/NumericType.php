<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Expression\Literal;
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

final readonly class NumericType extends AbstractType
{
    public function plus(self|int|float $value): self
    {
        return new self(new Plus($this->expression, $this->operand($value)));
    }

    public function minus(self|int|float $value): self
    {
        return new self(new Minus($this->expression, $this->operand($value)));
    }

    public function times(self|int|float $value): self
    {
        return new self(new Times($this->expression, $this->operand($value)));
    }

    public function divide(self|int|float $value): self
    {
        return new self(new Divide($this->expression, $this->operand($value)));
    }

    public function greater(self|int|float $value): BooleanType
    {
        return new BooleanType(new Greater($this->expression, $this->operand($value)));
    }

    public function greaterOrEquals(self|int|float $value): BooleanType
    {
        return new BooleanType(new GreaterOrEquals($this->expression, $this->operand($value)));
    }

    public function less(self|int|float $value): BooleanType
    {
        return new BooleanType(new Less($this->expression, $this->operand($value)));
    }

    public function lessOrEquals(self|int|float $value): BooleanType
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

    public function floor(): self
    {
        return new self(new Call(Func::Floor, SqlType::Numeric, null, $this->expression));
    }

    public function ceil(): self
    {
        return new self(new Call(Func::Ceil, SqlType::Numeric, null, $this->expression));
    }

    /** The remainder, with the sign of this value. */
    public function mod(self|int $divisor): self
    {
        return new self(new Call(Func::Mod, SqlType::Numeric, null, $this->expression, $this->operand($divisor)));
    }

    public function power(self|int|float $exponent): self
    {
        return new self(new Call(Func::Power, SqlType::Float, null, $this->expression, $this->operand($exponent)));
    }

    public function sqrt(): self
    {
        return new self(new Call(Func::Sqrt, SqlType::Float, null, $this->expression));
    }

    /** -1, 0 or 1. */
    public function sign(): self
    {
        return new self(new Call(Func::Sign, SqlType::Integer, null, $this->expression));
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

    public function toString(): StringType
    {
        return new StringType(\EugeneErg\Preparer\Expression\Cast::of($this->expression, \EugeneErg\Preparer\Schema\ColumnType::text()));
    }
}
