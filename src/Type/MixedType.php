<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\Greater;
use EugeneErg\Preparer\Expression\Function\GreaterOrEquals;
use EugeneErg\Preparer\Expression\Function\Less;
use EugeneErg\Preparer\Expression\Function\LessOrEquals;

/**
 * A value of unknown type: a column of a table that is not described ($t->col, {$t}.col). It is selected and
 * compared as it is; what needs to know the type asks for it: $t->column('at', Column::point())->x().
 */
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

    /** CAST(x AS integer) by the database's own rules, whatever the column is: see to(). */
    public function toInteger(): NumericType
    {
        return new NumericType(\EugeneErg\Preparer\Expression\Cast::of($this->expression, \EugeneErg\Preparer\Schema\ColumnType::integer()));
    }

    public function toNumeric(): NumericType
    {
        return new NumericType(\EugeneErg\Preparer\Expression\Cast::of($this->expression, \EugeneErg\Preparer\Schema\ColumnType::numeric()));
    }

    public function toString(): StringType
    {
        return new StringType(\EugeneErg\Preparer\Expression\Cast::of($this->expression, \EugeneErg\Preparer\Schema\ColumnType::text()));
    }

    /** Whatever the column is: 5 and 0.5 are true, 0 false, a text by its words (true, yes, on, 1…); another value fails. */
    public function toBoolean(): BooleanType
    {
        return new BooleanType(\EugeneErg\Preparer\Expression\Cast::of($this->expression, \EugeneErg\Preparer\Schema\ColumnType::boolean()));
    }

    public function toDateTime(): DateTimeType
    {
        return new DateTimeType(\EugeneErg\Preparer\Expression\Cast::of($this->expression, \EugeneErg\Preparer\Schema\ColumnType::dateTime()));
    }

    /**
     * This value (JSON or text with JSON) read as JSON, and the value at $path in it: ->json('user', 'age')->number().
     * Text that is not JSON fails in the database.
     */
    public function json(string|int ...$path): JsonType
    {
        return (new JsonType(new Call(Func::Cast, SqlType::Json, SqlType::Json->value, $this->expression)))->get(...$path);
    }

    /**
     * A function of a type (x(), length(), contains()…): which one is not known, so it is an error here, not in the database.
     *
     * @param list<mixed> $arguments
     */
    public function __call(string $function, array $arguments): never
    {
        $name = $this->expression instanceof Field ? $this->expression->name : null;

        throw new PlacementException(PlacementError::TypeUnknown, sprintf(
            $name === null ? '%s() is called on a value of unknown type.' : '%s() is called on "%s", a column of unknown type.',
            $function,
            $name ?? '',
        ));
    }
}
