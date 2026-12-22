<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Circle;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Geometry;
use EugeneErg\Preparer\PlaneFigure;
use EugeneErg\Preparer\Point;

/**
 * A circle (docs/geometry.md): PostgreSQL's circle, a checked LINESTRING(x y, r 0) in MySQL. It meets points of a
 * plane and circles, without PostGIS; = is the same centre and radius (PostgreSQL's own = compares areas).
 */
final readonly class CircleType extends PlaneFigureType
{
    public function center(): PointType
    {
        return new PointType(new Call(Func::CircleCenter, SqlType::Point, null, $this->expression));
    }

    public function radius(): NumericType
    {
        return new NumericType(new Call(Func::CircleRadius, SqlType::Float, null, $this->expression));
    }

    public function area(): NumericType
    {
        return new NumericType(new Call(Func::CircleArea, SqlType::Float, null, $this->expression));
    }

    /** Whether the point is inside: on the edge is not, as in every figure here. Of a circle — all of it, their edges may touch. */
    public function contains(GeometryType|PlaneFigureType|Geometry|PlaneFigure|string $other): BooleanType
    {
        return new BooleanType($this->meet(Func::CircleContains, SqlType::Boolean, $other));
    }

    public function within(GeometryType|PlaneFigureType|Geometry|PlaneFigure|string $other): BooleanType
    {
        $other = $other instanceof Circle ? self::figureValue($other) : $other;

        return $other instanceof self ? $other->contains($this) : throw self::stranger();
    }

    /** Whether they have a point in common, the edge too. */
    public function intersects(GeometryType|PlaneFigureType|Geometry|PlaneFigure|string $other): BooleanType
    {
        return $this->withinDistance($other, 0);
    }

    /** From its edge; 0 inside. */
    public function distance(GeometryType|PlaneFigureType|Geometry|PlaneFigure|string $other): NumericType
    {
        return new NumericType($this->meet(Func::CircleDistance, SqlType::Float, $other));
    }

    /** Whether the edge is no farther than $distance; a GiST index of a column of circles serves it (PostgreSQL). */
    public function withinDistance(GeometryType|PlaneFigureType|Geometry|PlaneFigure|string $other, NumericType|int|float $distance): BooleanType
    {
        return new BooleanType($this->meet(Func::CircleWithin, SqlType::Boolean, $other, $distance instanceof NumericType ? $distance->expression : new Literal($distance)));
    }

    private function meet(Func $fn, SqlType $type, GeometryType|PlaneFigureType|Geometry|PlaneFigure|string $other, Expression ...$more): Call
    {
        $other = match (true) {
            $other instanceof Circle => self::figureValue($other)->expression,
            $other instanceof self => $other->expression,
            default => self::pointOf($other) ?? throw self::stranger(),
        };

        return new Call($fn, $type, $other->sqlType()->value, $this->expression, $other, ...$more);
    }

    /** The other as a point of a plane, null when it is not known to be one. */
    public static function pointOf(GeometryType|PlaneFigureType|Geometry|PlaneFigure|string $other): ?Expression
    {
        return match (true) {
            $other instanceof PointType => $other->expression,
            $other instanceof Point => self::figureValue($other)->expression,
            $other instanceof Geometry, is_string($other) => GeometryType::asPoint(GeometryType::value($other)->expression),
            $other instanceof GeometryType => GeometryType::asPoint($other->expression),
            default => null,
        };
    }

    private static function stranger(): \InvalidArgumentException
    {
        return new \InvalidArgumentException('A circle meets points of a plane and circles: a figure of the standard is no such one, a point of it — ->to(Column::point()) (docs/geometry.md).');
    }
}
