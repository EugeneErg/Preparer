<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Geometry;
use EugeneErg\Preparer\PlaneFigure;

/**
 * An endless line ax + by + c = 0 (docs/geometry.md): PostgreSQL's line, a checked LINESTRING(a b, c 0) in MySQL. It
 * measures to points of a plane, without PostGIS; = is the same a, b and c, as written: {1,2,3} and {2,4,6} are one line, not one value.
 */
final readonly class LineType extends PlaneFigureType
{
    public function distance(GeometryType|PlaneFigureType|Geometry|PlaneFigure|string $other): NumericType
    {
        return new NumericType(new Call(Func::LineDistance, SqlType::Float, null, $this->expression, CircleType::pointOf($other) ?? throw self::stranger()));
    }

    /** No index serves it: PostgreSQL has none for lines. */
    public function withinDistance(GeometryType|PlaneFigureType|Geometry|PlaneFigure|string $other, NumericType|int|float $distance): BooleanType
    {
        return $this->distance($other)->lessOrEquals($distance);
    }

    public function contains(GeometryType|PlaneFigureType|Geometry|PlaneFigure|string $other): BooleanType
    {
        throw self::stranger();
    }

    public function within(GeometryType|PlaneFigureType|Geometry|PlaneFigure|string $other): BooleanType
    {
        throw self::stranger();
    }

    public function intersects(GeometryType|PlaneFigureType|Geometry|PlaneFigure|string $other): BooleanType
    {
        throw self::stranger();
    }

    private static function stranger(): \InvalidArgumentException
    {
        return new \InvalidArgumentException('An endless line measures to points of a plane only: distance(), withinDistance(); a line of two ends is a segment (docs/geometry.md).');
    }
}
