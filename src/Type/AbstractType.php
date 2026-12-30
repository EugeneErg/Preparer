<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use DateTimeInterface;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Expression\CasesOf;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\Between;
use EugeneErg\Preparer\Expression\Function\Coalesce;
use EugeneErg\Preparer\Expression\Function\Equals;
use EugeneErg\Preparer\Expression\Function\In;
use EugeneErg\Preparer\Expression\Function\IsNull;
use EugeneErg\Preparer\Expression\Function\NotEquals;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Syntax\Embeddable;

/**
 * A typed handle over an expression: what the user holds and chains.
 * The type decides which methods exist; the expression is what gets compiled.
 */
abstract readonly class AbstractType
{
    use Embeddable;

    final public function __construct(public Expression $expression)
    {
    }

    public function equals(self|int|float|string|bool|DateTimeInterface|\BackedEnum $value): BooleanType
    {
        return new BooleanType(new Equals($this->expression, $this->operand($value)));
    }

    public function notEquals(self|int|float|string|bool|DateTimeInterface|\BackedEnum $value): BooleanType
    {
        return new BooleanType(new NotEquals($this->expression, $this->operand($value)));
    }

    public function isNull(): BooleanType
    {
        return new BooleanType(new IsNull($this->expression));
    }

    /**
     * IN (a, b, …). NOT IN: ->in(…)->not(). Whether rows of a query have it: $orders->some($o->user_id->equals($u->id)).
     * A list of no values, ->in(...[]), is FALSE: nothing is in it; and NOT of it is TRUE, for a NULL too.
     */
    public function in(self|int|float|string|bool|DateTimeInterface|\BackedEnum ...$values): BooleanType
    {
        if ($values === []) {
            return new BooleanType(new Literal(false));
        }

        return new BooleanType(new In($this->expression, ...array_map($this->operand(...), array_values($values))));
    }

    /** BETWEEN low AND high, both included. */
    public function between(
        self|int|float|string|DateTimeInterface $low,
        self|int|float|string|DateTimeInterface $high,
    ): BooleanType {
        return new BooleanType(new Between($this->expression, $this->operand($low), $this->operand($high)));
    }

    /** The first of this and the others that is not NULL; the type stays this one's. */
    public function coalesce(self|int|float|string|bool|DateTimeInterface|\BackedEnum ...$others): static
    {
        return new static(new Coalesce($this->expression, ...array_map(fn (self|int|float|string|bool|DateTimeInterface|\BackedEnum $o): Expression => $this->operand($o), array_values($others))));
    }

    /**
     * Equal, with NULL as a value: NULL is the same as NULL and not the same as 1 — never unknown.
     * IS NOT DISTINCT FROM / <=>; in PostgreSQL it does not use a plain index, so equals() stays the default.
     */
    public function same(self|int|float|string|bool|DateTimeInterface|\BackedEnum|null $value): BooleanType
    {
        return new BooleanType(new Call(Func::Same, SqlType::Boolean, null, $this->expression, $value === null ? new Literal(null, $this->expression->sqlType()) : $this->operand($value)));
    }

    /**
     * CAST(x AS type), the type as a column's: $t->price->to(Column::decimal(10, 2)), $t->ip->to(Column::text()).
     * What is no value of the new type ('12abc' as a number) fails, in every database (docs/functions.md, Conversions).
     *
     * A column of unknown type is cast by the database's own rules (MySQL makes 12 of '12abc'); where the query
     * depends on what the column is — an address, an array — its type is asked for:
     * $table->column('x', Column::text())->to(Column::inet()).
     *
     * @template T of AbstractType
     * @param \EugeneErg\Preparer\Schema\Column<T> $type
     * @return T
     */
    public function to(\EugeneErg\Preparer\Schema\Column $type): self
    {
        /** @var T */
        return self::of(\EugeneErg\Preparer\Expression\Cast::of($this->expression, $type->type));
    }

    /** NULL when equal to $value, otherwise this value. */
    public function nullIf(self|int|float|string|bool|DateTimeInterface|\BackedEnum $value): static
    {
        return new static(new Call(Func::Nullif, $this->expression->sqlType(), null, $this->expression, $this->operand($value)));
    }

    protected function operand(self|int|float|string|bool|DateTimeInterface|\BackedEnum $value): Expression
    {
        if ($value instanceof self) {
            return \EugeneErg\Preparer\Expression\Moment::of($this->expression) ? \EugeneErg\Preparer\Expression\Moment::made($value->expression) : $value->expression;
        }

        $literal = new Literal(
            $value,
            is_int($value) || is_float($value) || $value instanceof DateTimeInterface || $value instanceof \BackedEnum && is_int($value->value) ? null : $this->expression->sqlType(),
        );
        CasesOf::check(CasesOf::of($this->expression), $literal, 'What it is compared with');

        // a date against a moment: the same moment, its offset kept (docs/functions.md)
        return \EugeneErg\Preparer\Expression\Moment::literal($literal, $this->expression);
    }

    /**
     * A PHP value as a value of queries: a list is an array (docs/arrays.md), the rest a literal of its type.
     * A list of mixed kinds is taken unless $strict: going into a column, it gets the column's type.
     *
     * A Range is a range (docs/ranges.md); one of no ends to tell its type (empty, or two missing ends) gets it
     * from the column it goes into.
     *
     * @param int|float|string|bool|DateTimeInterface|\BackedEnum|\DateInterval|\EugeneErg\Preparer\Range|\EugeneErg\Preparer\MultiRange|\EugeneErg\Preparer\Inet|\EugeneErg\Preparer\Geometry|\EugeneErg\Preparer\PlaneFigure|list<mixed>|null $value
     */
    public static function ofValue(int|float|string|bool|DateTimeInterface|\BackedEnum|\DateInterval|\EugeneErg\Preparer\Range|\EugeneErg\Preparer\MultiRange|\EugeneErg\Preparer\Inet|\EugeneErg\Preparer\Geometry|\EugeneErg\Preparer\PlaneFigure|array|null $value, bool $strict = false): self
    {
        return match (true) {
            $value instanceof \EugeneErg\Preparer\MultiRange => MultiRangeType::value($value),
            $value instanceof \EugeneErg\Preparer\Inet => InetType::value($value),
            $value instanceof \EugeneErg\Preparer\Geometry => GeometryType::value($value),
            $value instanceof \EugeneErg\Preparer\PlaneFigure => PlaneFigureType::figureValue($value),
            is_array($value) => new ArrayType(\EugeneErg\Preparer\Expression\Function\ArrayValue::ofList($value, null, $strict)),
            $value instanceof \EugeneErg\Preparer\Range => RangeType::value($value, $value->lower === null && $value->upper === null ? \EugeneErg\Preparer\Schema\ColumnType::bigInt() : null),
            default => self::of(new Literal($value)),
        };
    }

    /**
     * What columns are given, by their names.
     *
     * @internal
     *
     * @param array<string, AbstractType|int|float|string|bool|\DateTimeInterface|\BackedEnum|\DateInterval|\EugeneErg\Preparer\Range|\EugeneErg\Preparer\MultiRange|\EugeneErg\Preparer\Inet|\EugeneErg\Preparer\Geometry|\EugeneErg\Preparer\PlaneFigure|list<mixed>|null> $values
     * @return array<string, AbstractType>
     */
    public static function ofValues(array $values): array
    {
        $of = [];

        foreach ($values as $column => $value) {
            $of[(string) $column] = $value instanceof self ? $value : self::ofValue($value);
        }

        return $of;
    }

    public static function of(Expression $expression): self
    {
        return match ($expression->sqlType()) {
            SqlType::Integer, SqlType::Numeric, SqlType::Float => new NumericType($expression),
            SqlType::String => new StringType($expression),
            SqlType::Boolean => new BooleanType($expression),
            SqlType::DateTime => new DateTimeType($expression),
            SqlType::Time => new TimeType($expression),
            SqlType::Json => new JsonType($expression),
            SqlType::Months => new MonthsType($expression),
            SqlType::Duration => new DurationType($expression),
            SqlType::Interval => new IntervalType($expression),
            SqlType::Array => new ArrayType($expression),
            SqlType::Range => new RangeType($expression),
            SqlType::MultiRange => new MultiRangeType($expression),
            SqlType::Inet => new InetType($expression),
            SqlType::Set => new SetType($expression),
            SqlType::TextVector => new TextVectorType($expression),
            SqlType::Geometry => new GeometryType($expression),
            SqlType::Point => new PointType($expression),
            SqlType::SolidPolygon => new SolidPolygonType($expression),
            SqlType::Path => new PathType($expression),
            SqlType::Segment => new SegmentType($expression),
            SqlType::Box => new BoxType($expression),
            SqlType::Circle => new CircleType($expression),
            SqlType::Line => new LineType($expression),
            SqlType::Unknown => new MixedType($expression),
        };
    }
}
