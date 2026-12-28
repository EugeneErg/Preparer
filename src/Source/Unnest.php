<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\ArrayOf;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\ArrayCall;
use EugeneErg\Preparer\Expression\RangeOf;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\ArrayType;
use EugeneErg\Preparer\Type\JsonType;
use EugeneErg\Preparer\Type\MultiRangeType;
use EugeneErg\Preparer\Type\NumericType;
use EugeneErg\Preparer\Type\RangeType;
use EugeneErg\Preparer\Type\StringType;
use InvalidArgumentException;

/**
 * UNNEST(a, b, …) WITH ORDINALITY of the standard (docs/arrays.md): a row for each element, its number
 * from 1; of several arrays, side by side, the shorter ones run on with NULL. A NULL array has no
 * elements. It reads the arrays of the query it is joined to, written before it:
 *
 *     $tag = Unnest::of($t->tags);
 *     new SelectQuery(['tag' => $tag->value(), 'n' => $tag->ordinality()], (new Rows())->from($t)->from($tag));
 *
 * A multirange gives its ranges, in order (docs/ranges.md): Unnest::ranges($t->busy).
 *
 * @template T of AbstractType = AbstractType the type of the first array's elements
 */
final class Unnest implements Source, ReadsBeside
{
    /** @var list<Expression> */
    public readonly array $arrays;

    /** @var list<ArrayOf> */
    public readonly array $of;

    /** @var list<string> the value columns' names, then the ordinality's */
    public readonly array $names;

    /** @var RangeOf|null the multirange unnested, when it is one; its expression is the one of $arrays */
    public readonly ?RangeOf $ranges;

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
     * The ranges of a multirange, in order: UNNEST(m) WITH ORDINALITY.
     *
     * @template E of AbstractType
     * @param MultiRangeType<E> $multirange
     * @return self<RangeType<E>>
     */
    public static function ranges(MultiRangeType $multirange): self
    {
        /** @var self<RangeType<E>> */
        return new self([$multirange]);
    }

    /**
     * The members of a JSON object, a row for each: its name and its value, in the order of ->keys(). JSON of another kind fails.
     *
     *     $m = Unnest::members($o->prices);
     *     (new Rows())->from($o)->from($m)->select(['name' => $m->key(), 'price' => $m->value()->number()]);
     *
     * @return self<JsonType>
     */
    public static function members(JsonType $object): self
    {
        $values = new ArrayType(new ArrayCall(Func::JsonValues, new ArrayOf(ColumnType::json()), null, $object->expression));

        /** @var self<JsonType> */
        return new self([$values, $object->keys()], ['value', 'key', 'ordinality']);
    }

    /** The name of the member: of members() only. */
    public function key(): StringType
    {
        return count($this->arrays) === 2 && $this->arrays[1] instanceof ArrayCall && $this->arrays[1]->fn === Func::JsonKeys
            ? new StringType(new Field($this, $this->names[1], SqlType::String))
            : throw new InvalidArgumentException('Elements of an array have a number, ->ordinality(); a key is of Unnest::members($json).');
    }

    /**
     * @param list<ArrayType<AbstractType>|MultiRangeType<AbstractType>> $arrays
     * @param list<string> $names
     */
    private function __construct(array $arrays, array $names = [])
    {
        $first = $arrays[0] ?? null;
        $this->ranges = $first instanceof MultiRangeType ? $first->ends() : null;

        if ($this->ranges !== null && count($arrays) !== 1) {
            throw new InvalidArgumentException('UNNEST of a multirange takes it alone.');
        }

        $this->arrays = array_map(static fn (ArrayType|MultiRangeType $a): Expression => $a->expression, $arrays);
        $this->of = array_map(
            static fn (ArrayType|MultiRangeType $a): ArrayOf => $a instanceof ArrayType ? $a->elements() : throw new InvalidArgumentException('UNNEST of a multirange takes it alone.'),
            $this->ranges === null ? $arrays : [],
        );
        $this->names = $names === [] ? [...array_map(static fn (int $i): string => self::defaultName($i), array_keys($arrays)), 'ordinality'] : $names;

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
        return new self(array_map(fn (Expression $e): ArrayType|MultiRangeType => $this->ranges !== null ? new MultiRangeType($e) : new ArrayType($e), $this->arrays), $names);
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

    public function reads(): array
    {
        return $this->arrays;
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
        if ($this->ranges !== null && $array === 0) {
            /** @var T */
            return AbstractType::of(new Field($this, $this->names[0], SqlType::Range));
        }

        $of = $this->of[$array] ?? throw new InvalidArgumentException(sprintf('UNNEST of %d arrays has no array %d.', count($this->of), $array));

        /** @var T */
        return AbstractType::of($of->read(new Field($this, $this->names[$array], $of->elementType())));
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
