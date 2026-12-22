<?php

declare(strict_types=1);

namespace EugeneErg\Preparer;

/** A figure on a plane of PostgreSQL's own kind (docs/geometry.md): Point, SolidPolygon, Path, Segment, Box, Circle, Line. */
interface PlaneFigure extends \Stringable
{
    /** The same figure of the standard, in SRID 0; a circle and a line are none: an error. */
    public function geometry(): Geometry;

    /** Its points as x y,x y,…: every digit. */
    public function text(): string;
}
