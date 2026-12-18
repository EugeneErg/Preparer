<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Expression\Function\Concat;
use EugeneErg\Preparer\Expression\Function\Length;
use EugeneErg\Preparer\Expression\Function\Like;
use EugeneErg\Preparer\Expression\Function\Lower;
use EugeneErg\Preparer\Expression\Function\Upper;
use EugeneErg\Preparer\Expression\Literal;

final readonly class StringType extends AbstractType
{
    /** % any run, _ one character. */
    public function like(self|string $pattern): BooleanType
    {
        return new BooleanType(new Like($this->expression, $this->operand($pattern)));
    }

    public function lower(): self
    {
        return new self(new Lower($this->expression));
    }

    public function upper(): self
    {
        return new self(new Upper($this->expression));
    }

    /** In characters. */
    public function length(): NumericType
    {
        return new NumericType(new Length($this->expression));
    }

    /** NULL if any part is NULL. */
    public function concat(self|string ...$parts): self
    {
        return new self(new Concat(
            $this->expression,
            ...array_map(fn (self|string $p) => $p instanceof self ? $p->expression : new Literal($p), array_values($parts)),
        ));
    }

    /** LIKE without regard to case, in both databases (MySQL's LIKE otherwise follows the collation). */
    public function ilike(self|string $pattern): BooleanType
    {
        return new BooleanType(new Call(Func::Ilike, SqlType::Boolean, null, $this->expression, $this->operand($pattern)));
    }

    /** From the $from-th character (1-based), $length of them or to the end. */
    public function substring(NumericType|int $from, NumericType|int|null $length = null): self
    {
        $arguments = [$this->expression, $this->number($from)];

        if ($length !== null) {
            $arguments[] = $this->number($length);
        }

        return new self(new Call(Func::Substring, SqlType::String, null, ...$arguments));
    }

    /** Without spaces at both ends. */
    public function trim(): self
    {
        return new self(new Call(Func::Trim, SqlType::String, null, $this->expression));
    }

    public function trimLeft(): self
    {
        return new self(new Call(Func::Ltrim, SqlType::String, null, $this->expression));
    }

    public function trimRight(): self
    {
        return new self(new Call(Func::Rtrim, SqlType::String, null, $this->expression));
    }

    /** Every occurrence of $search replaced. */
    public function replace(self|string $search, self|string $replacement): self
    {
        return new self(new Call(Func::Replace, SqlType::String, null, $this->expression, $this->operand($search), $this->operand($replacement)));
    }

    /** Where $needle starts (1-based), 0 when it is not there. */
    public function position(self|string $needle): NumericType
    {
        return new NumericType(new Call(Func::Position, SqlType::Integer, null, $this->operand($needle), $this->expression));
    }

    public function left(NumericType|int $length): self
    {
        return new self(new Call(Func::Left, SqlType::String, null, $this->expression, $this->number($length)));
    }

    public function right(NumericType|int $length): self
    {
        return new self(new Call(Func::Right, SqlType::String, null, $this->expression, $this->number($length)));
    }

    /** Filled on the left to $length characters (cut to it when longer). */
    public function padLeft(NumericType|int $length, string $fill = ' '): self
    {
        return new self(new Call(Func::Lpad, SqlType::String, null, $this->expression, $this->number($length), new Literal($fill)));
    }

    public function padRight(NumericType|int $length, string $fill = ' '): self
    {
        return new self(new Call(Func::Rpad, SqlType::String, null, $this->expression, $this->number($length), new Literal($fill)));
    }

    public function reverse(): self
    {
        return new self(new Call(Func::Reverse, SqlType::String, null, $this->expression));
    }

    public function toInteger(): NumericType
    {
        return new NumericType(new Call(Func::Cast, SqlType::Integer, SqlType::Integer->value, $this->expression));
    }

    public function toNumeric(): NumericType
    {
        return new NumericType(new Call(Func::Cast, SqlType::Numeric, SqlType::Numeric->value, $this->expression));
    }

    /** 'Y-m-d H:i:s' (or 'Y-m-d') as a date and time. */
    public function toDateTime(): DateTimeType
    {
        return new DateTimeType(new Call(Func::Cast, SqlType::DateTime, SqlType::DateTime->value, $this->expression));
    }

    private function number(NumericType|int $value): \EugeneErg\Preparer\Expression\Expression
    {
        return $value instanceof NumericType ? $value->expression : new Literal($value);
    }
}
