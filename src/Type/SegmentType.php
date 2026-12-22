<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

/** A segment (docs/geometry.md): PostgreSQL's lseg, a LINESTRING of two points in MySQL. */
final readonly class SegmentType extends PlaneFigureType
{
    public function length(): NumericType
    {
        return $this->figure()->length();
    }
}
