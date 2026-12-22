<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Circle;
use EugeneErg\Preparer\Geometry;
use EugeneErg\Preparer\Line;
use EugeneErg\Preparer\PlaneFigure;

/**
 * A point of a plane (docs/geometry.md): PostgreSQL's own point, POINT SRID 0 in MySQL. With other such points it
 * is measured by PostgreSQL itself, without PostGIS; with any other figure — as a figure of the standard.
 */
final readonly class PointType extends PlaneFigureType
{
    public function x(): NumericType
    {
        return $this->measured()->x();
    }

    public function y(): NumericType
    {
        return $this->measured()->y();
    }

    public function within(GeometryType|PlaneFigureType|Geometry|PlaneFigure|string $other): BooleanType
    {
        return self::own($other)?->contains($this) ?? parent::within($other);
    }

    public function intersects(GeometryType|PlaneFigureType|Geometry|PlaneFigure|string $other): BooleanType
    {
        return self::own($other)?->intersects($this) ?? parent::intersects($other);
    }

    public function distance(GeometryType|PlaneFigureType|Geometry|PlaneFigure|string $other): NumericType
    {
        return self::own($other)?->distance($this) ?? parent::distance($other);
    }

    public function withinDistance(GeometryType|PlaneFigureType|Geometry|PlaneFigure|string $other, NumericType|int|float $distance): BooleanType
    {
        return self::own($other)?->withinDistance($this, $distance) ?? parent::withinDistance($other, $distance);
    }

    /** A circle or an endless line: they measure to points by functions of their own. */
    private static function own(GeometryType|PlaneFigureType|Geometry|PlaneFigure|string $other): CircleType|LineType|null
    {
        $other = $other instanceof Circle || $other instanceof Line ? self::figureValue($other) : $other;

        return $other instanceof CircleType || $other instanceof LineType ? $other : null;
    }

    /** Itself: GeometryType::unify() sees what it meets. */
    protected function measured(): GeometryType
    {
        return new GeometryType($this->expression);
    }
}
