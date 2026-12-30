<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\ArrayOf;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Literal;

/** ARRAY[a, b, …]: an array of these elements, of the type $of says (docs/arrays.md). */
final readonly class ArrayValue extends FunctionCall
{
    public function __construct(public ArrayOf $of, Expression ...$elements)
    {
        parent::__construct(...$elements);
    }

    /**
     * A PHP list as an array; $of — the type to hold it, else one is found from the values.
     *
     * @param array<mixed> $values
     */
    public static function ofList(array $values, ?ArrayOf $of = null, bool $strict = true): self
    {
        if (!array_is_list($values)) {
            throw new \InvalidArgumentException('An array is a PHP list: keys 0, 1, 2…; an associative array is not one (docs/arrays.md).');
        }

        $of ??= ArrayOf::ofValues($values, $strict);
        $type = $of->elementType();

        return self::fitted($of->unlimited(), ...array_map(
            static fn (mixed $value): Expression => match (true) {
                $value instanceof Expression => $of->held($value),
                is_array($value) && $of->nested() => self::ofList($value, $of->inner(), $strict),
                $value === null && $of->nested() => new Literal(null, SqlType::Array),
                is_int($value) || is_float($value) || is_string($value) || is_bool($value) || $value instanceof \BackedEnum || $value === null => new Literal($value, $type),
                $value instanceof \DateTimeInterface => $of->element->timeZone ? (new Literal($value))->asMoment() : new Literal($value),
                $value instanceof \DateInterval => self::interval(new Literal($value), $type),
                default => throw new \InvalidArgumentException('An array element is an integer, a float, a string, a boolean, a date, an interval or null (docs/arrays.md).'),
            },
            $values,
        ));
    }

    /** The same elements held as $of says: PHP values of a column's type, down into inner arrays. */
    public function retyped(ArrayOf $of): self
    {
        return self::fitted($of, ...array_map(
            static fn (Expression $e): Expression => match (true) {
                $e instanceof self && $of->nested() => $e->retyped($of->inner()),
                $e instanceof Literal && !$of->nested() && in_array($of->elementType(), [SqlType::Months, SqlType::Duration, SqlType::Interval], true) => self::interval($e, $of->elementType()),
                $e instanceof Literal && !$of->nested() => $of->element->timeZone ? $e->retyped($of->elementType())->asMoment() : $e->retyped($of->elementType()),
                default => $e,
            },
            $this->arguments->toArray(),
        ));
    }

    /** An interval as one of the array's family: months into a mixed one, and so on (Intervals::convert). */
    private static function interval(Literal $literal, SqlType $family): Literal
    {
        $from = $literal->sqlType();

        if ($literal->value === null || $from === $family || !in_array($from, [SqlType::Months, SqlType::Duration, SqlType::Interval], true)
            || !(is_int($literal->value) || is_string($literal->value))) {
            return $literal->retyped($family);
        }

        return new Literal(\EugeneErg\Preparer\Value\Intervals::convert($literal->value, $from, $family), $family);
    }

    /**
     * A matrix's rows are of one length, none NULL or empty: rows written as values are checked here; a row
     * that is an expression makes the value an array of arrays of the standard, checked when it is written.
     */
    private static function fitted(ArrayOf $of, Expression ...$elements): self
    {
        if (!$of->matrix) {
            return new self($of, ...$elements);
        }

        $lengths = [];

        foreach ($elements as $row) {
            if ($row instanceof Literal && $row->value === null) {
                throw new \InvalidArgumentException('A row of a matrix is not NULL (docs/arrays.md).');
            }

            if (!$row instanceof self) {
                return new self($of->free(), ...$elements);
            }

            $lengths[count($row->arguments->toArray())] = true;
        }

        if (isset($lengths[0]) || count($lengths) > 1) {
            throw new \InvalidArgumentException('The rows of a matrix are of one length, none empty (docs/arrays.md).');
        }

        return new self($of, ...$elements);
    }

    public function sqlType(): SqlType
    {
        return SqlType::Array;
    }

    public function identity(): string
    {
        return 'array#' . $this->of->identity() . '(' . $this->arguments->identity() . ')';
    }
}
