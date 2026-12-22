<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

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

    /** Itself: GeometryType::unify() sees what it meets. */
    protected function measured(): GeometryType
    {
        return new GeometryType($this->expression);
    }
}
