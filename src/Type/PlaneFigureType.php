<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Box;
use EugeneErg\Preparer\Circle;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Geometry;
use EugeneErg\Preparer\Line;
use EugeneErg\Preparer\Path;
use EugeneErg\Preparer\PlaneFigure;
use EugeneErg\Preparer\Point;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Segment;
use EugeneErg\Preparer\SolidPolygon;

/**
 * A figure on a plane of PostgreSQL's own kind (docs/geometry.md): a point, a solid polygon, a path, a segment, a box, a circle, a line. = is the
 * same points in the same order. It measures and meets others as the figure of the standard it is, figure():
 * in PostgreSQL by PostGIS.
 */
abstract readonly class PlaneFigureType extends AbstractType
{
    /** A PHP figure as a value of its own type. */
    public static function figureValue(PlaneFigure $value): self
    {
        if ($value instanceof Point) {
            return new PointType(GeometryType::asPoint(GeometryType::value($value->geometry())->expression) ?? throw new \LogicException('A point is one.'));
        }

        [$type, $option] = match (true) {
            $value instanceof SolidPolygon => [SqlType::SolidPolygon, 'polygon'],
            $value instanceof Path => [SqlType::Path, $value->closed ? 'closed' : 'open'],
            $value instanceof Segment => [SqlType::Segment, 'segment'],
            $value instanceof Box => [SqlType::Box, 'box'],
            $value instanceof Circle => [SqlType::Circle, 'circle'],
            $value instanceof Line => [SqlType::Line, 'line'],
            default => throw new \InvalidArgumentException(sprintf('No type for %s.', $value::class)),
        };
        $call = new Call(Func::PlaneValue, $type, $option, new Literal($value->text(), SqlType::String));

        return match ($type) {
            SqlType::SolidPolygon => new SolidPolygonType($call),
            SqlType::Path => new PathType($call),
            SqlType::Box => new BoxType($call),
            SqlType::Circle => new CircleType($call),
            SqlType::Line => new LineType($call),
            default => new SegmentType($call),
        };
    }

    /** A figure of the standard as one of $type, where it is one: else an error. */
    public static function ofGeometry(SqlType $type, Geometry $value): self
    {
        return self::figureValue(match ($type) {
            SqlType::SolidPolygon => SolidPolygon::ofGeometry($value),
            SqlType::Path => Path::ofGeometry($value),
            SqlType::Segment => Segment::ofGeometry($value),
            SqlType::Box => Box::ofGeometry($value),
            SqlType::Point => Point::ofGeometry($value),
            SqlType::Circle, SqlType::Line => throw new \InvalidArgumentException(sprintf('No figure of the standard is a %s: not %s (docs/geometry.md).', $type->value, $value)),
            default => throw new \LogicException('Not a figure of a plane: ' . $type->value),
        });
    }

    /** It as a figure of the standard, in SRID 0. */
    public function figure(): GeometryType
    {
        return new GeometryType(GeometryType::asFigure($this->expression));
    }

    public function equals(AbstractType|PlaneFigure|int|float|string|bool|\DateTimeInterface $value): BooleanType
    {
        return parent::equals($this->alike($value));
    }

    public function notEquals(AbstractType|PlaneFigure|int|float|string|bool|\DateTimeInterface $value): BooleanType
    {
        return parent::notEquals($this->alike($value));
    }

    public function same(AbstractType|PlaneFigure|int|float|string|bool|\DateTimeInterface|null $value): BooleanType
    {
        return parent::same($value === null ? null : $this->alike($value));
    }

    public function nullIf(AbstractType|PlaneFigure|int|float|string|bool|\DateTimeInterface $value): static
    {
        return parent::nullIf($this->alike($value));
    }

    public function in(AbstractType|PlaneFigure|int|float|string|bool|\DateTimeInterface|SelectQuery ...$values): BooleanType
    {
        return parent::in(...array_map(fn (mixed $v): AbstractType|SelectQuery => $v instanceof SelectQuery ? $v : $this->alike($v), array_values($values)));
    }

    /** Whether the other is inside: a boundary is not, as the standard has it. */
    public function contains(GeometryType|self|Geometry|PlaneFigure|string $other): BooleanType
    {
        return $this->measured()->contains($other);
    }

    public function within(GeometryType|self|Geometry|PlaneFigure|string $other): BooleanType
    {
        return $this->measured()->within($other);
    }

    public function intersects(GeometryType|self|Geometry|PlaneFigure|string $other): BooleanType
    {
        return $this->measured()->intersects($other);
    }

    public function distance(GeometryType|self|Geometry|PlaneFigure|string $other): NumericType
    {
        return $this->measured()->distance($other);
    }

    public function withinDistance(GeometryType|self|Geometry|PlaneFigure|string $other, NumericType|int|float $distance): BooleanType
    {
        return $this->measured()->withinDistance($other, $distance);
    }

    /** What the functions are of. */
    protected function measured(): GeometryType
    {
        return $this->figure();
    }

    private function alike(AbstractType|PlaneFigure|int|float|string|bool|\DateTimeInterface $value): AbstractType
    {
        $value = $value instanceof PlaneFigure ? self::figureValue($value) : $value;

        return $value instanceof self && $value->expression->sqlType() === $this->expression->sqlType()
            ? $value
            : throw new \InvalidArgumentException('A figure of a plane is compared with one of its own type; with other figures — by figure() (docs/geometry.md).');
    }
}
