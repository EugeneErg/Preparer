<?php

declare(strict_types=1);

namespace EugeneErg\Preparer;

use InvalidArgumentException;

/**
 * An endless straight line on a plane (docs/geometry.md): the points where ax + by + c = 0 — PostgreSQL's line. No
 * figure of the standard: a distance from it to a point is all it measures. With two ends it is a Segment.
 */
final readonly class Line implements PlaneFigure
{
    use PlanePoints;

    private function __construct(public float $a, public float $b, public float $c)
    {
    }

    /** ax + by + c = 0; a and b are not both 0 — PostgreSQL takes for 0 what is up to 0.000001. */
    public static function of(int|float $a, int|float $b, int|float $c): self
    {
        [[$a, $b], [$c]] = self::finite([[$a, $b], [$c, 0]]);

        return max(abs($a), abs($b)) > 1e-6 ? new self($a + 0.0, $b + 0.0, $c + 0.0) : throw new InvalidArgumentException('Of a line ax + by + c = 0, a and b are not both 0; PostgreSQL takes for 0 what is up to 0.000001: multiply all three.');
    }

    /**
     * Through two points.
     *
     * @param Point|array{int|float, int|float} $p
     * @param Point|array{int|float, int|float} $q
     */
    public static function through(Point|array $p, Point|array $q): self
    {
        [$p, $q] = self::finite([$p instanceof Point ? [$p->x, $p->y] : $p, $q instanceof Point ? [$q->x, $q->y] : $q]);

        return $p !== $q ? self::of($p[1] - $q[1], $q[0] - $p[0], $p[0] * $q[1] - $q[0] * $p[1]) : throw new InvalidArgumentException('A line goes through two different points.');
    }

    /** From what a database returns: PostgreSQL's {1,2,3}; MySQL's LINESTRING(1 2, 3 0). */
    public static function fromDatabase(string $value): self
    {
        if (preg_match('/^\{([^,]+),([^,]+),([^,]+)\}$/', $value, $m) === 1) {
            [[$a, $b], [$c]] = self::parse("(($m[1],$m[2]),($m[3],0))") + [1 => [0.0, 0.0]];

            return new self($a, $b, $c);
        }

        [[$a, $b], [$c]] = Segment::fromDatabase($value)->ends();

        return new self($a, $b, $c);
    }

    public function geometry(): Geometry
    {
        throw new InvalidArgumentException('An endless line is no figure of the standard: it measures distances to points (docs/geometry.md).');
    }

    public function text(): string
    {
        return self::write([[$this->a, $this->b], [$this->c, 0.0]]);
    }

    /** As PostgreSQL writes it: {1,2,3}. */
    public function __toString(): string
    {
        return '{' . implode(',', array_map(static fn (float $n): string => Geometry::text($n), [$this->a, $this->b, $this->c])) . '}';
    }
}
