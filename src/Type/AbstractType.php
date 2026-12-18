<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Equals;
use EugeneErg\Preparer\Expression\Function\IsNull;
use EugeneErg\Preparer\Expression\Function\NotEquals;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Syntax\Embeddable;

/**
 * A typed handle over an expression: what the user holds and chains.
 * The type decides which methods exist; the expression is what gets compiled.
 */
abstract readonly class AbstractType
{
    use Embeddable;

    final public function __construct(public Expression $expression)
    {
    }

    public function equals(self|int|float|string|bool $value): BooleanType
    {
        return new BooleanType(new Equals($this->expression, $this->operand($value)));
    }

    public function notEquals(self|int|float|string|bool $value): BooleanType
    {
        return new BooleanType(new NotEquals($this->expression, $this->operand($value)));
    }

    public function isNull(): BooleanType
    {
        return new BooleanType(new IsNull($this->expression));
    }

    protected function operand(self|int|float|string|bool $value): Expression
    {
        if ($value instanceof self) {
            return $value->expression;
        }

        return new Literal($value, is_int($value) || is_float($value) ? null : $this->expression->sqlType());
    }

    public static function of(Expression $expression): self
    {
        return match ($expression->sqlType()) {
            SqlType::Integer, SqlType::Numeric => new NumericType($expression),
            SqlType::String => new StringType($expression),
            SqlType::Boolean => new BooleanType($expression),
            SqlType::Unknown => new MixedType($expression),
        };
    }
}
