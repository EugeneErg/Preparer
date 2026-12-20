<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\ArrayOf;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\ArrayType;
use EugeneErg\Preparer\Type\NumericType;
use InvalidArgumentException;

/**
 * UNNEST(a, b, …) WITH ORDINALITY of the standard (docs/arrays.md): a row for each element, its number
 * from 1; of several arrays, side by side, the shorter ones run on with NULL. A NULL array has no
 * elements. It reads the arrays of the query it is joined to, written before it:
 *
 *     $tag = Unnest::of($t->tags);
 *     $q->from($t)->from($tag)->select(['tag' => $tag->value(), 'n' => $tag->ordinality()]);
 *
 * @template T of AbstractType = AbstractType the type of the first array's elements
 */
final class Unnest implements Source
{
    /** @var list<Expression> */
    public readonly array $arrays;

    /** @var list<ArrayOf> */
    public readonly array $of;

    /** @var list<string> the value columns' names, then the ordinality's */
    public readonly array $names;

    /**
     * @template E of AbstractType
     * @param ArrayType<E> $array
     * @param ArrayType<AbstractType> ...$more
     * @return self<E>
     */
    public static function of(ArrayType $array, ArrayType ...$more): self
    {
        /** @var self<E> */
        return new self([$array, ...array_values($more)]);
    }

    /**
     * @param list<ArrayType<AbstractType>> $arrays
     * @param list<string> $names
     */
    private function __construct(array $arrays, array $names = [])
    {
        $this->arrays = array_map(static fn (ArrayType $a): Expression => $a->expression, $arrays);
        $this->of = array_map(static fn (ArrayType $a): ArrayOf => $a->elements(), $arrays);
        $this->names = $names === [] ? [...array_map(self::defaultName(...), array_keys($arrays)), 'ordinality'] : $names;

        if (count($this->names) !== count($arrays) + 1 || count(array_unique(array_map('strtolower', $this->names))) !== count($this->names)) {
            throw new InvalidArgumentException('UNNEST names each array\'s column and the ordinality, all different.');
        }
    }

    /**
     * The same arrays with columns of these names: AS u(tag, n).
     *
     * @param list<string> $names a value column for each array, then the ordinality
     * @return self<T>
     */
    public function named(array $names): self
    {
        /** @var self<T> */
        return new self(array_map(static fn (Expression $e): ArrayType => new ArrayType($e), $this->arrays), $names);
    }

    /** @internal What the value column of this name holds, when its elements are arrays. */
    public function elementOf(string $name): ?ArrayOf
    {
        $i = array_search($name, $this->names, true);

        return is_int($i) && isset($this->of[$i]) && $this->of[$i]->nested() ? $this->of[$i]->inner() : null;
    }

    /** @internal The array the value column of this name is taken from; null for the ordinality. */
    public function arrayOf(string $name): ?ArrayOf
    {
        $i = array_search($name, $this->names, true);

        return is_int($i) ? $this->of[$i] ?? null : null;
    }

    /** The column of this name: a value or the ordinality; null when there is none. */
    public function column(string $name): ?AbstractType
    {
        foreach ($this->names as $i => $own) {
            if (strtolower($own) === strtolower($name)) {
                return $i === count($this->arrays) ? $this->ordinality() : $this->value($i);
            }
        }

        return null;
    }

    /**
     * The element: of the first array, or of the $array-th (from 0) when there are several.
     *
     * @return ($array is 0 ? T : AbstractType)
     */
    public function value(int $array = 0): AbstractType
    {
        $of = $this->of[$array] ?? throw new InvalidArgumentException(sprintf('UNNEST of %d arrays has no array %d.', count($this->of), $array));

        /** @var T */
        return AbstractType::of(new Field($this, $this->names[$array], $of->elementType()));
    }

    /** WITH ORDINALITY: the element's number, from 1. */
    public function ordinality(): NumericType
    {
        return new NumericType(new Field($this, $this->names[count($this->arrays)], SqlType::Integer));
    }

    /** The default name of the $array-th value column: value, value2, value3… */
    private static function defaultName(int $array): string
    {
        return $array === 0 ? 'value' : 'value' . ($array + 1);
    }
}
