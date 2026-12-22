<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

/** A box (docs/geometry.md): a rectangle along the axes — PostgreSQL's box, a checked POLYGON in MySQL. */
final readonly class BoxType extends PlaneFigureType
{
    /** PostgreSQL's own box = box compares these; equals() here compares the corners. */
    public function area(): NumericType
    {
        return $this->figure()->area();
    }
}
