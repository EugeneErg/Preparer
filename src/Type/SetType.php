<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use DateTimeInterface;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\Equals;
use EugeneErg\Preparer\Expression\Function\NotEquals;
use EugeneErg\Preparer\Expression\SetOf;
use InvalidArgumentException;

/**
 * Some of a list of values (docs/set.md): MySQL's SET, an array of PostgreSQL's own enum. In queries it is the
 * number of its bits in both, as MySQL's SET + 0 — the order its values are written in does not count:
 *
 *     $t->tags->has('a');                 // (tags & 1) <> 0
 *     $t->tags->with(['b'])->equals('a,b');
 *
 * A value as text is MySQL's: 'a,c'; or a list: ['a', 'c']. A value not in the list fails now.
 */
final readonly class SetType extends AbstractType
{
    /**
     * These values of $of's list.
     *
     * @param list<string>|string $values
     */
    public static function value(SetOf $of, array|string $values): self
    {
        return new self(new Call(Func::SetMask, SqlType::Set, $of->option(), new \EugeneErg\Preparer\Expression\Literal($of->bits($values), SqlType::String)));
    }

    /**
     * Whether it has $value: has('a'); any of a list: has(['a', 'b']).
     *
     * @param list<string>|string $values
     */
    public function has(array|string $values): BooleanType
    {
        return $this->test(Func::SetHasAny, is_string($values) ? [$values] : $values);
    }

    /** @param list<string> $values whether it has all of them */
    public function hasAll(array $values): BooleanType
    {
        return $this->test(Func::SetHasAll, $values);
    }

    /**
     * It and these values.
     *
     * @param list<string>|string $values
     */
    public function with(array|string $values): self
    {
        return $this->made(Func::SetWith, $values);
    }

    /**
     * It without these values.
     *
     * @param list<string>|string $values
     */
    public function without(array|string $values): self
    {
        return $this->made(Func::SetWithout, $values);
    }

    /** How many values it has. */
    public function count(): NumericType
    {
        return new NumericType(new Call(Func::SetCount, SqlType::Integer, $this->values()->option(), $this->expression));
    }

    /** Whether it has no value. */
    public function isEmpty(): BooleanType
    {
        return $this->equals([]);
    }

    /**
     * The same values, written in any order: equals('c,a') of a set 'a,c' is true.
     *
     * @param AbstractType|list<string>|int|float|string|bool|DateTimeInterface|\BackedEnum $value
     */
    public function equals(AbstractType|array|int|float|string|bool|DateTimeInterface|\BackedEnum $value): BooleanType
    {
        return new BooleanType(new Equals($this->expression, $this->operand($value)));
    }

    /** @param AbstractType|list<string>|int|float|string|bool|DateTimeInterface|\BackedEnum $value */
    public function notEquals(AbstractType|array|int|float|string|bool|DateTimeInterface|\BackedEnum $value): BooleanType
    {
        return new BooleanType(new NotEquals($this->expression, $this->operand($value)));
    }

    /** @internal Its list of values. */
    public function values(): SetOf
    {
        return SetOf::of($this->expression) ?? throw new InvalidArgumentException('A set of no known values: a column of a table.');
    }

    /** @param AbstractType|list<string>|int|float|string|bool|DateTimeInterface|\BackedEnum $value */
    protected function operand(AbstractType|array|int|float|string|bool|DateTimeInterface|\BackedEnum $value): Expression
    {
        return match (true) {
            $value instanceof self => $value->expression,
            is_string($value) => self::value($this->values(), $value)->expression,
            is_array($value) => self::value($this->values(), array_map(static fn (int|float|string|bool $v): string => (string) $v, $value))->expression,
            default => throw new InvalidArgumentException('A set is compared with a set: its values as a list or as text.'),
        };
    }

    /** @param list<string> $values */
    private function test(Func $fn, array $values): BooleanType
    {
        return new BooleanType(new Call($fn, SqlType::Boolean, $this->values()->option(), $this->expression, self::value($this->values(), $values)->expression));
    }

    /** @param list<string>|string $values */
    private function made(Func $fn, array|string $values): self
    {
        return new self(new Call($fn, SqlType::Set, $this->values()->option(), $this->expression, self::value($this->values(), $values)->expression));
    }
}
