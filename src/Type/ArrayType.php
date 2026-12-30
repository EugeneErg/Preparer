<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Expression\Function\Coalesce;
use DateTimeInterface;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\ArrayOf;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\ArrayCall;
use EugeneErg\Preparer\Expression\Function\ArrayValue;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\Not;
use EugeneErg\Preparer\Expression\JsonMembers;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Schema\ColumnType;
use InvalidArgumentException;

/**
 * A list of values of one type, the standard's ARRAY (docs/arrays.md): T[] in PostgreSQL, a JSON array in
 * MySQL, a PHP list. Elements are numbered from 1; reading outside the array fails, as the standard says.
 *
 *     $t->tags->at(1);                  // tags[1]
 *     $t->tags->count();                // CARDINALITY(tags)
 *     $t->tags->has('php');             // 'php' = ANY (tags)
 *     $t->tags->concat(['new']);        // tags || ARRAY['new']
 *
 * @template-covariant T of AbstractType = AbstractType the type of its elements
 */
final readonly class ArrayType extends AbstractType
{
    /**
     * The i-th element, from 1. Outside 1…count() — a failure (the standard's array element error);
     * a NULL array or index — NULL. Of a list read from JSON, past its end — NULL, as a member that is not there.
     *
     * @return T
     */
    public function at(NumericType|int $index): AbstractType
    {
        $of = $this->elements();
        $fn = JsonMembers::isList($this->expression) ? Func::JsonArrayAt : Func::ArrayAt;

        if ($of->nested()) {
            $inner = new ArrayCall($fn, $of->inner(), $of->option(), $this->expression, self::number($index));

            /** @var T */
            return AbstractType::of($inner);
        }

        /** @var T */
        return AbstractType::of($of->read(new Call($fn, $of->elementType(), $of->option(), $this->expression, self::number($index))));
    }

    /** CARDINALITY: how many elements, NULLs among them. */
    public function count(): NumericType
    {
        return new NumericType(new Call(Func::ArrayCount, SqlType::Integer, $this->elements()->option(), $this->expression));
    }

    /** ARRAY_MAX_CARDINALITY: the most elements the type allows; NULL without a limit. */
    public function maxCount(): NumericType
    {
        return new NumericType(new Literal($this->elements()->max, SqlType::Integer));
    }

    /**
     * TRIM_ARRAY: without the last $count elements. Below 0 or more than count() — a failure.
     *
     * @return self<T>
     */
    public function trim(NumericType|int $count): self
    {
        return $this->arrayCall(Func::ArrayTrim, self::number($count));
    }

    /**
     * This array with the $index-th element (from 1) set to $value — what SET a[i] = x writes, as the
     * standard says: past the end the array grows, the elements between are NULL; a NULL array, an index
     * below 1 or NULL fail.
     *
     *     $rows->update($t, ['tags' => $t->tags->with(3, 'new')]);
     *
     * @param AbstractType|list<mixed>|DateTimeInterface|\DateInterval|int|float|string|bool|\BackedEnum|null $value
     * @return self<T>
     */
    public function with(NumericType|int $index, AbstractType|array|DateTimeInterface|\DateInterval|int|float|string|bool|\BackedEnum|null $value): self
    {
        // a row of another length would be no matrix: the array of arrays of the standard
        if ($this->elements()->matrix) {
            return $this->loose()->with($index, $value);
        }

        $of = $this->elements();
        $element = match (true) {
            $value instanceof AbstractType => $of->held($value->expression),
            is_array($value) && $of->nested() => ArrayValue::ofList($value, $of->inner()),
            $of->nested() => $value === null ? new Literal(null, SqlType::Array) : throw new InvalidArgumentException('An element of an array of arrays is an array.'),
            is_array($value) => throw new InvalidArgumentException('An element of this array is not an array.'),
            $value instanceof \DateInterval => self::interval($value, $of->elementType()),
            default => $of->element->timeZone ? (new Literal($value, $of->elementType()))->asMoment() : new Literal($value, $of->elementType()),
        };

        return $this->arrayCall(Func::ArrayWith, self::number($index), $element);
    }

    /**
     * a || b: this array, then that one.
     *
     * @param self<AbstractType>|list<mixed> $other
     * @return self<T>
     */
    public function concat(self|array $other): self
    {
        if ($this->elements()->matrix) {
            return $this->loose()->concat($other);
        }

        return $this->arrayCall(Func::ArrayConcat, $this->array($other));
    }

    /**
     * The first that is not NULL; a list is an array of the same elements: $own->arrayAgg($o->id)->coalesce([]) is empty
     * where there are no rows.
     *
     * @param AbstractType|list<mixed>|DateTimeInterface|int|float|string|bool|\BackedEnum ...$others
     */
    public function coalesce(AbstractType|array|DateTimeInterface|int|float|string|bool|\BackedEnum ...$others): static
    {
        return new static(new Coalesce($this->loose()->expression, ...array_map($this->arrayOperand(...), array_values($others))));
    }

    /**
     * CAST(a AS T ARRAY): each element cast to $element.
     *
     * @return self<AbstractType>
     */
    public function cast(ColumnType $element): self
    {
        if ($this->elements()->matrix) {
            return $this->loose()->cast($element);
        }

        ColumnType::array($element); // refuses an element an array cannot hold
        $of = new ArrayOf($element);

        // an array of arrays: the leaves are cast, the arrays stay as they are — of the same depth
        if ($of->depth() !== $this->elements()->depth()) {
            throw new InvalidArgumentException('An array is cast to an array of the same depth: ' . $this->elements()->depth() . ' levels here, ' . $of->depth() . ' asked (docs/arrays.md).');
        }

        return new self(new ArrayCall(Func::ArrayCast, $of, $this->comparable()->option() . '|' . $of->option(), $this->expression));
    }

    /** An interval as an element of an array of $family: months into a mixed one, and so on (Intervals::convert). */
    private static function interval(\DateInterval $value, SqlType $family): Literal
    {
        [$from, $number] = \EugeneErg\Preparer\Value\Intervals::of($value);

        return new Literal(\EugeneErg\Preparer\Value\Intervals::convert($number, $from, $family), $family);
    }

    /**
     * The array as a JSON array, the same in both databases (docs/arrays.md): numbers as JSON numbers
     * (a decimal with its scale), strings, booleans, NULL as null; a date "2026-01-02", a time
     * "2026-01-02T03:04:05.000000", a moment in UTC "2026-01-02T00:04:05.000000+00:00"; arrays of arrays
     * as arrays of arrays. A NULL array — NULL.
     */
    public function toJson(): JsonType
    {
        $of = $this->elements();

        if ($of->matrix) {
            return $this->loose()->toJson();
        }

        return new JsonType(new Call(Func::ArrayToJson, SqlType::Json, $of->option(), $this->expression));
    }

    /**
     * The elements in one string, $separator between them: ['a', 'b'] ->toString(', ') is 'a, b'. NULLs are left out, or
     * written as $null; an empty array is an empty string. Elements of other types are cast to text first.
     */
    public function toString(StringType|string $separator, ?string $null = null): StringType
    {
        $of = $this->elements();

        if ($of->nested() || $of->matrix) {
            throw new InvalidArgumentException('An array of arrays has no one string: take the elements first, or ->toJson().');
        }

        $strings = $of->elementType() === SqlType::String ? $this : $this->cast(ColumnType::text());

        return new StringType(new Call(
            Func::JoinArray,
            SqlType::String,
            null,
            $strings->expression,
            $separator instanceof StringType ? $separator->expression : new Literal($separator),
            ...($null === null ? [] : [new Literal($null)]),
        ));
    }

    /**
     * Equal as the standard says: the same count and each element equal; NULL where it depends on a NULL
     * element ([1, NULL] = [1, NULL] is NULL). same() takes NULL as a value.
     *
     * @param AbstractType|list<mixed> $value
     */
    public function equals(AbstractType|array|int|float|string|bool|DateTimeInterface|\BackedEnum $value): BooleanType
    {
        if ($this->elements()->matrix) {
            return $this->loose()->equals($value);
        }

        return new BooleanType(new Call(Func::ArrayEquals, SqlType::Boolean, $this->comparable()->option(), $this->expression, $this->arrayOperand($value)));
    }

    /** @param AbstractType|list<mixed> $value */
    public function notEquals(AbstractType|array|int|float|string|bool|DateTimeInterface|\BackedEnum $value): BooleanType
    {
        return new BooleanType(new Not($this->equals($value)->expression));
    }

    /**
     * Less as rows are: by the first elements that are not equal; NULL when one of them is NULL
     * ([1, NULL] < [1, 2] is NULL); equal up to the shorter one — the shorter is less.
     *
     * @param self<AbstractType>|list<mixed> $other
     */
    public function less(self|array $other): BooleanType
    {
        return $this->ordered(Func::ArrayLess, $other);
    }

    /** @param self<AbstractType>|list<mixed> $other */
    public function lessOrEquals(self|array $other): BooleanType
    {
        return $this->ordered(Func::ArrayLessOrEquals, $other);
    }

    /** @param self<AbstractType>|list<mixed> $other */
    public function greater(self|array $other): BooleanType
    {
        return $this->ordered(Func::ArrayGreater, $other);
    }

    /** @param self<AbstractType>|list<mixed> $other */
    public function greaterOrEquals(self|array $other): BooleanType
    {
        return $this->ordered(Func::ArrayGreaterOrEquals, $other);
    }

    /**
     * x = ANY (a): TRUE if an element equals $value; NULL if none does but one is NULL; else FALSE — as IN.
     * In an array of arrays $value is an array, equal as equals() says.
     *
     * @param AbstractType|list<mixed>|DateTimeInterface|\DateInterval|int|float|string|bool|\BackedEnum $value
     */
    public function has(AbstractType|array|DateTimeInterface|\DateInterval|int|float|string|bool|\BackedEnum $value): BooleanType
    {
        $of = $this->elements();

        if ($of->matrix) {
            return $this->loose()->has($value);
        }

        $element = match (true) {
            $value instanceof self => $value->loose()->expression,
            $value instanceof AbstractType => $of->held($value->expression),
            // in an array of arrays, an element is an array: equal as = says, down to the leaves
            is_array($value) && $of->nested() => ArrayValue::ofList($value, $of->inner()),
            is_array($value) => throw new InvalidArgumentException('An element of this array is not an array.'),
            $of->nested() => throw new InvalidArgumentException('An element of an array of arrays is an array.'),
            $value instanceof \DateInterval => self::interval($value, $of->elementType()),
            default => $of->element->timeZone ? (new Literal($value, $of->elementType()))->asMoment() : new Literal($value, $of->elementType()),
        };

        return new BooleanType(new Call(Func::ArrayHas, SqlType::Boolean, $this->comparable()->option(), $this->expression, $element));
    }

    /**
     * Every element of $other is here, each as has() decides it; an empty $other — TRUE.
     *
     * @param self<AbstractType>|list<mixed> $other
     */
    public function contains(self|array $other): BooleanType
    {
        if ($this->elements()->matrix) {
            return $this->loose()->contains($other);
        }

        return new BooleanType(new Call(Func::ArrayContains, SqlType::Boolean, $this->comparable()->option(), $this->expression, $this->array($other)));
    }

    /**
     * Some element of $other is here, each as has() decides it; an empty $other — FALSE.
     *
     * @param self<AbstractType>|list<mixed> $other
     */
    public function overlaps(self|array $other): BooleanType
    {
        if ($this->elements()->matrix) {
            return $this->loose()->overlaps($other);
        }

        return new BooleanType(new Call(Func::ArrayOverlaps, SqlType::Boolean, $this->comparable()->option(), $this->expression, $this->array($other)));
    }

    public function elements(): ArrayOf
    {
        return ArrayOf::of($this->expression)
            ?? throw new InvalidArgumentException('The type of these array elements is not known: declare the column (docs/arrays.md).');
    }

    /** @param self<AbstractType>|list<mixed> $other */
    private function ordered(Func $fn, self|array $other): BooleanType
    {
        if ($this->elements()->matrix) {
            return $this->loose()->ordered($fn, $other);
        }

        // a uuid is small hex digits and dashes in their places: ordered alike by every collation
        $leaf = $this->elements()->leaf();

        // a time of day too: 03:04:05 — digits in their places
        if ($leaf->sqlType() === SqlType::String && !in_array($leaf->kind, [\EugeneErg\Preparer\Schema\TypeKind::Uuid, \EugeneErg\Preparer\Schema\TypeKind::Time], true)) {
            throw new InvalidArgumentException('Arrays of strings have no < and >: the order of strings is each database\'s collation (docs/functions.md).');
        }

        return new BooleanType(new Call($fn, SqlType::Boolean, $this->comparable()->option(), $this->expression, $this->array($other)));
    }

    private function comparable(): ArrayOf
    {
        $of = $this->elements();

        return $of->leaf()->kind !== TypeKind::Json ? $of : throw new InvalidArgumentException('An array of JSON is read, by at(), count(), trim() and Unnest: other operations are of the JSON it is taken from.');
    }

    /** @return self<T> */
    private function arrayCall(Func $fn, Expression ...$arguments): self
    {
        $of = $fn === Func::ArrayTrim ? $this->elements() : $this->comparable();

        /** @var self<T> */
        return new self(new ArrayCall($fn, $of->unlimited(), $of->option(), $this->expression, ...$arguments));
    }

    /** @param self<AbstractType>|list<mixed> $other */
    private function array(self|array $other): Expression
    {
        return $other instanceof self ? $other->loose()->expression : ArrayValue::ofList($other, $this->elements());
    }

    /**
     * A matrix as the array of arrays of the standard (jsonb in PostgreSQL): for what may give rows of
     * different lengths, and to meet such arrays. Any other array — itself.
     *
     * @return self<T>
     */
    public function loose(): self
    {
        $of = ArrayOf::of($this->expression);

        /** @var self<T> */
        return $of !== null && $of->matrix ? new self(new ArrayCall(Func::ArrayCast, $of->free(), $of->option() . '|' . $of->free()->option(), $this->expression)) : $this;
    }

    /** @param AbstractType|list<mixed> $value */
    private function arrayOperand(AbstractType|array|int|float|string|bool|DateTimeInterface|\BackedEnum $value): Expression
    {
        return match (true) {
            $value instanceof self, is_array($value) => $this->array($value),
            default => throw new InvalidArgumentException('An array is compared with an array.'),
        };
    }

    private static function number(NumericType|int $value): Expression
    {
        return $value instanceof NumericType ? $value->expression : new Literal($value);
    }
}
