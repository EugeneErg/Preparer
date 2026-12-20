<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use DateTimeInterface;
use EugeneErg\Preparer\Enum\Bounds;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\RangeCall;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\RangeOf;
use EugeneErg\Preparer\Range;
use EugeneErg\Preparer\Schema\ColumnType;
use InvalidArgumentException;

/**
 * A range of values (docs/ranges.md): PostgreSQL's range types, a JSON value of ours in MySQL.
 *
 *     $t->during->contains(new DateTimeImmutable('2026-01-15'));   // during @> '2026-01-15'
 *     $t->during->overlaps(Range::of($from, $to));                  // during && …
 *     $t->during->lower();                                          // lower(during)
 *
 * @template-covariant T of AbstractType = AbstractType the type of its ends
 */
final readonly class RangeType extends AbstractType
{
    /**
     * A range of these ends: values, expressions, null for no end; $element — the type of the ends, found
     * from the values when not given.
     *
     * @return self<AbstractType>
     */
    public static function make(
        AbstractType|DateTimeInterface|int|string|null $lower,
        AbstractType|DateTimeInterface|int|string|null $upper,
        Bounds $bounds = Bounds::ClosedOpen,
        ?ColumnType $element = null,
    ): self {
        $element ??= self::elementOf($lower) ?? self::elementOf($upper) ?? throw new InvalidArgumentException('A range of two missing ends: give its element type.');
        $of = new RangeOf(ColumnType::rangeOf($element)->element ?? $element); // refuses ends a range cannot have

        return new self(new RangeCall(Func::RangeMake, $of, $of->option() . '|' . $bounds->value, self::end($lower, $of), self::end($upper, $of)));
    }

    /**
     * A PHP range as a value of $element's ends.
     *
     * @return self<AbstractType>
     */
    public static function value(Range $range, ?ColumnType $element = null): self
    {
        if ($range->empty) {
            $of = new RangeOf($element ?? throw new InvalidArgumentException('An empty range: give its element type.'));

            return new self(new RangeCall(Func::RangeEmpty, $of, $of->option()));
        }

        return self::make($range->lower, $range->upper, $range->bounds, $element);
    }

    /** Whether $value is in the range — an element (range @> element) or a whole range (range @> range). */
    public function contains(self|Range|AbstractType|DateTimeInterface|int|string $value): BooleanType
    {
        $of = $this->ends();

        return match (true) {
            $value instanceof self || $value instanceof Range => new BooleanType(new Call(Func::RangeContains, SqlType::Boolean, $of->option(), $this->expression, $this->other($value)->expression)),
            default => new BooleanType(new Call(Func::RangeHas, SqlType::Boolean, $of->option(), $this->expression, self::end($value, $of))),
        };
    }

    /** Whether the range is in $other: range <@ other. */
    public function within(self|Range $other): BooleanType
    {
        $other = $this->other($other);

        return new BooleanType(new Call(Func::RangeContains, SqlType::Boolean, $this->ends()->option(), $other->expression, $this->expression));
    }

    /** Whether the ranges have a value in common: range && other. Empty ranges overlap nothing. */
    public function overlaps(self|Range $other): BooleanType
    {
        return new BooleanType(new Call(Func::RangeOverlaps, SqlType::Boolean, $this->ends()->option(), $this->expression, $this->other($other)->expression));
    }

    /**
     * The lower end; NULL for no end or an empty range.
     *
     * @return T
     */
    public function lower(): AbstractType
    {
        /** @var T */
        return AbstractType::of(new Call(Func::RangeLower, $this->ends()->elementType(), $this->ends()->option(), $this->expression));
    }

    /**
     * The upper end; NULL for no end or an empty range.
     *
     * @return T
     */
    public function upper(): AbstractType
    {
        /** @var T */
        return AbstractType::of(new Call(Func::RangeUpper, $this->ends()->elementType(), $this->ends()->option(), $this->expression));
    }

    /** Whether the lower end is in the range: lower_inc. */
    public function lowerIn(): BooleanType
    {
        return $this->flag(Func::RangeLowerIn);
    }

    /** Whether the upper end is in the range: upper_inc. */
    public function upperIn(): BooleanType
    {
        return $this->flag(Func::RangeUpperIn);
    }

    /** Whether there is no lower end: lower_inf. */
    public function lowerEndless(): BooleanType
    {
        return $this->flag(Func::RangeLowerEndless);
    }

    /** Whether there is no upper end: upper_inf. */
    public function upperEndless(): BooleanType
    {
        return $this->flag(Func::RangeUpperEndless);
    }

    public function isEmpty(): BooleanType
    {
        return $this->flag(Func::RangeIsEmpty);
    }

    /** @internal What the range holds; a range of unknown ends cannot be worked on. */
    public function ends(): RangeOf
    {
        return RangeOf::of($this->expression) ?? throw new InvalidArgumentException('A range of unknown ends: a column of a table, or RangeType::make().');
    }

    private function flag(Func $fn): BooleanType
    {
        return new BooleanType(new Call($fn, SqlType::Boolean, $this->ends()->option(), $this->expression));
    }

    /** @return self<AbstractType> */
    private function other(self|Range $other): self
    {
        $of = $this->ends();

        if ($other instanceof Range) {
            return self::value($other, $of->element);
        }

        if (RangeOf::of($other->expression)?->elementType() !== $of->elementType()) {
            throw new InvalidArgumentException('Ranges of other ends: ' . (RangeOf::of($other->expression)?->option() ?? 'unknown') . ' and ' . $of->option() . '.');
        }

        return $other;
    }

    private static function end(AbstractType|DateTimeInterface|int|string|null $value, RangeOf $of): Expression
    {
        if ($value instanceof AbstractType) {
            return $value->expression;
        }

        $literal = new Literal($value, $of->elementType());

        // a date of PHP into a range of moments: the same moment, its offset kept
        return $of->element->timeZone ? $literal->asMoment() : $literal;
    }

    private static function elementOf(AbstractType|DateTimeInterface|int|string|null $value): ?ColumnType
    {
        return match (true) {
            is_int($value) => ColumnType::bigInt(),
            is_string($value) => ColumnType::decimal(65, 30),
            $value instanceof DateTimeInterface => ColumnType::dateTime(),
            $value instanceof AbstractType => \EugeneErg\Preparer\Expression\ArrayOf::ofElement($value->expression)->element,
            default => null,
        };
    }
}
