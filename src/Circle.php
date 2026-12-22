<?php

declare(strict_types=1);

namespace EugeneErg\Preparer;

use InvalidArgumentException;

/**
 * A circle on a plane (docs/geometry.md): its centre and radius — PostgreSQL's circle. No figure of the standard's
 * simple ones: it meets points and circles only.
 */
final readonly class Circle implements PlaneFigure
{
    use PlanePoints;

    /** @param array{float, float} $center */
    private function __construct(public array $center, public float $radius)
    {
    }

    /** @param Point|array{int|float, int|float} $center */
    public static function of(Point|array $center, int|float $radius): self
    {
        [$center, [$radius]] = self::finite([$center instanceof Point ? [$center->x, $center->y] : $center, [$radius, 0]]);

        return $radius >= 0 ? new self($center, $radius + 0.0) : throw new InvalidArgumentException('A radius is 0 or more.');
    }

    /** From what a database returns: PostgreSQL's <(1,2),3>, NaN and Infinity too; MySQL's LINESTRING(1 2, 3 0). */
    public static function fromDatabase(string $value): self
    {
        if (preg_match('/^<\(([^,()]+),([^,()]+)\),([^,()]+)>$/', $value, $m) === 1) {
            [$center, [$radius]] = self::parse("(($m[1],$m[2]),($m[3],0))") + [1 => [0.0, 0.0]];

            return new self($center, $radius);
        }

        [$center, $end] = Segment::fromDatabase($value)->ends();

        return new self($center, $end[0]);
    }

    public function geometry(): Geometry
    {
        throw new InvalidArgumentException('A circle is no figure of the standard: it contains and measures points and circles (docs/geometry.md).');
    }

    public function text(): string
    {
        return self::write([$this->center, [$this->radius, 0.0]]);
    }

    /** As PostgreSQL writes it: <(1,2),3>. */
    public function __toString(): string
    {
        return '<' . self::pairs([$this->center]) . ',' . Geometry::text($this->radius) . '>';
    }
}
