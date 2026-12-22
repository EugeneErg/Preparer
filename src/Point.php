<?php

declare(strict_types=1);

namespace EugeneErg\Preparer;

use InvalidArgumentException;

/**
 * A point of a plane (docs/geometry.md): x and y, nothing else — PostgreSQL's own point. A point of the standard,
 * with its coordinate system (and a height), is a Geometry.
 */
final readonly class Point implements PlaneFigure
{
    use PlanePoints;

    private function __construct(public float $x, public float $y)
    {
    }

    public static function of(int|float $x, int|float $y): self
    {
        return new self(...self::finite([[$x, $y]])[0]);
    }

    /** From a point of the standard in SRID 0. */
    public static function ofGeometry(Geometry $figure): self
    {
        [$x, $y] = $figure->coordinates + [null, null];

        return $figure->type === 'Point' && $figure->srid === 0 && $figure->dimension === Enum\Dimension::XY && is_float($x) && is_float($y)
            ? new self($x, $y)
            : throw new InvalidArgumentException(sprintf('A point of a plane is POINT(x y) in SRID 0: not %s (docs/geometry.md).', $figure));
    }

    /** From what a database returns: PostgreSQL's (1,2), NaN and Infinity too; MySQL's POINT. */
    public static function fromDatabase(string $value): self
    {
        return str_starts_with($value, '(') ? new self(...self::parse('(' . $value . ')')[0]) : self::ofGeometry(Geometry::fromDatabase($value));
    }

    public function geometry(): Geometry
    {
        return Geometry::point($this->x, $this->y);
    }

    public function text(): string
    {
        return self::write([[$this->x, $this->y]]);
    }

    /** As PostgreSQL writes it: (1,2). */
    public function __toString(): string
    {
        return self::pairs([[$this->x, $this->y]]);
    }
}
