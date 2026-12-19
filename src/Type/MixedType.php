<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\Greater;
use EugeneErg\Preparer\Expression\Function\GreaterOrEquals;
use EugeneErg\Preparer\Expression\Function\Less;
use EugeneErg\Preparer\Expression\Function\LessOrEquals;

/** A value of unknown type: a column written in the string syntax without a type ({$t}.col). */
final readonly class MixedType extends AbstractType
{
    public function greater(AbstractType|int|float|string $value): BooleanType
    {
        return new BooleanType(new Greater($this->expression, $this->operand($value)));
    }

    public function greaterOrEquals(AbstractType|int|float|string $value): BooleanType
    {
        return new BooleanType(new GreaterOrEquals($this->expression, $this->operand($value)));
    }

    public function less(AbstractType|int|float|string $value): BooleanType
    {
        return new BooleanType(new Less($this->expression, $this->operand($value)));
    }

    public function lessOrEquals(AbstractType|int|float|string $value): BooleanType
    {
        return new BooleanType(new LessOrEquals($this->expression, $this->operand($value)));
    }

    /**
     * This value (JSON or text with JSON) read as JSON, and the value at $path in it: ->json('user', 'age')->number().
     * Text that is not JSON fails in the database.
     */
    public function json(string|int ...$path): JsonType
    {
        return (new JsonType(new Call(Func::Cast, SqlType::Json, SqlType::Json->value, $this->expression)))->get(...$path);
    }
}
