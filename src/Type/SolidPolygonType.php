<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

/** A solid polygon (docs/geometry.md): one outline, no holes — PostgreSQL's polygon, a checked POLYGON in MySQL. */
final readonly class SolidPolygonType extends PlaneFigureType
{
    public function area(): NumericType
    {
        return $this->figure()->area();
    }
}
