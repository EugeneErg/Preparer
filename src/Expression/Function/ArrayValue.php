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

        return new self($of->unlimited(), ...array_map(
            static fn (mixed $value): Expression => match (true) {
                $value instanceof Expression => $value,
                is_array($value) && $of->nested() => self::ofList($value, $of->inner(), $strict),
                $value === null && $of->nested() => new Literal(null, SqlType::Array),
                is_int($value) || is_float($value) || is_string($value) || is_bool($value) || $value === null => new Literal($value, $type),
                $value instanceof \DateTimeInterface => new Literal($value),
                default => throw new \InvalidArgumentException('An array element is an integer, a float, a string, a boolean or null (docs/arrays.md).'),
            },
            $values,
        ));
    }

    /** The same elements held as $of says: PHP values of a column's type, down into inner arrays. */
    public function retyped(ArrayOf $of): self
    {
        return new self($of, ...array_map(
            static fn (Expression $e): Expression => match (true) {
                $e instanceof self && $of->nested() => $e->retyped($of->inner()),
                $e instanceof Literal && !$of->nested() => new Literal($e->value, $of->elementType()),
                default => $e,
            },
            $this->arguments->toArray(),
        ));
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
