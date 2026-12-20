<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use DateTimeInterface;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\RangeCall;
use EugeneErg\Preparer\Expression\RangeOf;
use EugeneErg\Preparer\MultiRange;
use EugeneErg\Preparer\Range;
use EugeneErg\Preparer\Schema\ColumnType;
use InvalidArgumentException;

/**
 * Ranges apart (docs/ranges.md): PostgreSQL's multirange types, a JSON array of ours in MySQL. A range given
 * where a multirange is wanted is the multirange of it; + and - always have an answer here:
 *
 *     $t->busy->minus(Range::of(4, 5));   // {[1,9)} - [4,5) is {[1,4), [5,9)}
 *
 * @template-covariant T of AbstractType = AbstractType the type of its ends
 */
final readonly class MultiRangeType extends AbstractType
{
    /**
     * The multirange of these ranges: in order, those that overlap or meet joined, the empty ones gone.
     *
     * @param RangeType<AbstractType>|Range ...$ranges
     * @return self<AbstractType>
     */
    public static function make(?ColumnType $element = null, RangeType|Range ...$ranges): self
    {
        $values = array_values(array_map(static fn (RangeType|Range $r): RangeType => $r instanceof Range ? RangeType::value($r, $element) : $r, $ranges));
        $of = $element !== null ? new RangeOf(ColumnType::rangeOf($element)->element ?? $element)
            : ($values !== [] ? $values[0]->ends() : throw new InvalidArgumentException('A multirange of no ranges: give its element type.'));

        foreach ($values as $value) {
            if ($value->ends()->elementType() !== $of->elementType()) {
                throw new InvalidArgumentException('Ranges of other ends: ' . $value->ends()->option() . ' and ' . $of->option() . '.');
            }
        }

        $multi = $of->multi();

        return new self(new RangeCall(Func::MultiMake, $multi, $multi->option(), ...array_map(static fn (RangeType $r): \EugeneErg\Preparer\Expression\Expression => $r->expression, $values)));
    }

    /**
     * A PHP multirange as a value of $element's ends; of no ranges to tell them, of integers (a column it
     * goes into gives its own).
     *
     * @return self<AbstractType>
     */
    public static function value(MultiRange $multirange, ?ColumnType $element = null): self
    {
        $known = array_values(array_filter($multirange->ranges, static fn (Range $r): bool => !$r->empty && ($r->lower !== null || $r->upper !== null)));
        $element ??= $known === [] ? ColumnType::bigInt() : RangeType::value($known[0])->ends()->element;

        return self::make($element, ...$multirange->ranges);
    }

    /** Whether $value is in it: an element, a range or a multirange — multirange @> value. */
    public function contains(self|RangeType|Range|MultiRange|AbstractType|DateTimeInterface|int|string $value): BooleanType
    {
        $of = $this->ends();

        if (!$value instanceof self && !$value instanceof RangeType && !$value instanceof Range && !$value instanceof MultiRange) {
            return new BooleanType(new Call(Func::RangeHas, SqlType::Boolean, $of->option(), $this->expression, RangeType::end($value, $of)));
        }

        return new BooleanType(new Call(Func::RangeContains, SqlType::Boolean, $of->option(), $this->expression, $this->other($value)->expression));
    }

    /** Whether it is in $other: multirange <@ other. */
    public function within(self|RangeType|Range|MultiRange $other): BooleanType
    {
        return new BooleanType(new Call(Func::RangeContains, SqlType::Boolean, $this->ends()->option(), $this->other($other)->expression, $this->expression));
    }

    /** Whether they have a value in common: multirange && other. */
    public function overlaps(self|RangeType|Range|MultiRange $other): BooleanType
    {
        return new BooleanType(new Call(Func::RangeOverlaps, SqlType::Boolean, $this->ends()->option(), $this->expression, $this->other($other)->expression));
    }

    /** Whether all of it is before all of $other: multirange << other; {} is before nothing. */
    public function before(self|RangeType|Range|MultiRange $other): BooleanType
    {
        return $this->test(Func::RangeBefore, $this, $this->other($other));
    }

    /** Whether all of it is after all of $other: multirange >> other. */
    public function after(self|RangeType|Range|MultiRange $other): BooleanType
    {
        return $this->test(Func::RangeBefore, $this->other($other), $this);
    }

    /** Whether it meets $other with no gap and no value in common: multirange -|- other. */
    public function adjacent(self|RangeType|Range|MultiRange $other): BooleanType
    {
        return $this->test(Func::RangeAdjacent, $this, $this->other($other));
    }

    /** Whether it goes no further right than $other: multirange &< other. */
    public function endsNotAfter(self|RangeType|Range|MultiRange $other): BooleanType
    {
        return $this->test(Func::RangeEndsNotAfter, $this, $this->other($other));
    }

    /** Whether it goes no further left than $other: multirange &> other. */
    public function startsNotBefore(self|RangeType|Range|MultiRange $other): BooleanType
    {
        return $this->test(Func::RangeStartsNotBefore, $this, $this->other($other));
    }

    /**
     * The one range from its lower end to its upper, the gaps filled: range_merge; the empty range of {}.
     *
     * @return RangeType<T>
     */
    public function merge(): RangeType
    {
        $of = $this->ends();

        /** @var RangeType<T> */
        return new RangeType(new RangeCall(Func::RangeMerge, $of->multi(false), $of->option(), $this->expression));
    }

    /**
     * The values of both: multirange + other.
     *
     * @return self<T>
     */
    public function union(self|RangeType|Range|MultiRange $other): self
    {
        return $this->made(Func::RangeUnion, $other);
    }

    /**
     * The values in both: multirange * other.
     *
     * @return self<T>
     */
    public function intersect(self|RangeType|Range|MultiRange $other): self
    {
        return $this->made(Func::RangeIntersect, $other);
    }

    /**
     * The values not in $other: multirange - other; a range taken from the middle leaves two.
     *
     * @return self<T>
     */
    public function minus(self|RangeType|Range|MultiRange $other): self
    {
        return $this->made(Func::RangeMinus, $other);
    }

    /**
     * The lower end of its first range; NULL for no end or {}.
     *
     * @return T
     */
    public function lower(): AbstractType
    {
        /** @var T */
        return AbstractType::of(new Call(Func::RangeLower, $this->ends()->elementType(), $this->ends()->option(), $this->expression));
    }

    /**
     * The upper end of its last range; NULL for no end or {}.
     *
     * @return T
     */
    public function upper(): AbstractType
    {
        /** @var T */
        return AbstractType::of(new Call(Func::RangeUpper, $this->ends()->elementType(), $this->ends()->option(), $this->expression));
    }

    /** Whether it has no range: {}. */
    public function isEmpty(): BooleanType
    {
        return new BooleanType(new Call(Func::RangeIsEmpty, SqlType::Boolean, $this->ends()->option(), $this->expression));
    }

    /** @internal What it holds; a multirange of unknown ends cannot be worked on. */
    public function ends(): RangeOf
    {
        $of = RangeOf::of($this->expression);

        return $of !== null && $of->multi ? $of : throw new InvalidArgumentException('A multirange of unknown ends: a column of a table, or MultiRangeType::make().');
    }

    /** @param self<AbstractType> $a @param self<AbstractType> $b */
    private function test(Func $fn, self $a, self $b): BooleanType
    {
        return new BooleanType(new Call($fn, SqlType::Boolean, $this->ends()->option(), $a->expression, $b->expression));
    }

    /** @return self<T> */
    private function made(Func $fn, self|RangeType|Range|MultiRange $other): self
    {
        $of = $this->ends();

        /** @var self<T> */
        return new self(new RangeCall($fn, $of, $of->option(), $this->expression, $this->other($other)->expression));
    }

    /** @return self<AbstractType> */
    private function other(self|RangeType|Range|MultiRange $other): self
    {
        $of = $this->ends();
        $other = match (true) {
            $other instanceof MultiRange => self::value($other, $of->element),
            $other instanceof Range => self::make($of->element, $other),
            $other instanceof RangeType => self::make(null, $other),
            default => $other,
        };

        if ($other->ends()->elementType() !== $of->elementType()) {
            throw new InvalidArgumentException('Multiranges of other ends: ' . $other->ends()->option() . ' and ' . $of->option() . '.');
        }

        return $other;
    }
}
