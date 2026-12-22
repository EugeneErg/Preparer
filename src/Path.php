<?php

declare(strict_types=1);

namespace EugeneErg\Preparer;

use InvalidArgumentException;

/**
 * A path (docs/geometry.md): points on a plane joined one after another — PostgreSQL's path. Open, or closed: its
 * last point joined to the first. A closed path is a line around, not the area inside: that is a SolidPolygon.
 */
final readonly class Path implements PlaneFigure
{
    use PlanePoints;

    /** @param non-empty-list<array{float, float}> $points of a closed one too, each once */
    private function __construct(public array $points, public bool $closed)
    {
    }

    /** @param array<array-key, array{int|float, int|float}> $points two or more */
    public static function open(array $points): self
    {
        $list = self::finite($points);

        return count($list) >= 2 ? new self($list, false) : throw new InvalidArgumentException('A path has two points at least.');
    }

    /** @param array<array-key, array{int|float, int|float}> $points two or more; the first repeated at the end is taken as the path closed */
    public static function closed(array $points): self
    {
        $list = self::finite($points);

        if (count($list) > 2 && $list[0] === $list[count($list) - 1]) {
            array_pop($list);
        }

        return count($list) >= 2 ? new self($list, true) : throw new InvalidArgumentException('A path has two points at least.');
    }

    /** From a line of the standard on a plane: an open path of the same points, also where it ends at its start. */
    public static function ofGeometry(Geometry $figure): self
    {
        if ($figure->type !== 'LineString' || $figure->srid !== 0 || $figure->coordinates === []) {
            throw new InvalidArgumentException(sprintf('A path is a line on a plane (SRID 0): not %s (docs/geometry.md).', $figure));
        }

        /** @var list<array{float, float}> $points */
        $points = $figure->coordinates;

        return self::open($points);
    }

    /** From what a database returns: PostgreSQL's [(0,0),(4,0)] and ((0,0),(4,0)); MySQL's line, a closed one in a MULTILINESTRING. */
    public static function fromDatabase(string $value): self
    {
        if (str_starts_with($value, '[(') || str_starts_with($value, '((')) {
            return new self(self::parse($value), $value[0] === '(');
        }

        $figure = Geometry::fromDatabase($value);

        if ($figure->type !== 'MultiLineString') {
            return self::ofGeometry($figure);
        }

        /** @var list<list<array{float, float}>> $lines */
        $lines = $figure->coordinates;
        $points = $lines[0] ?? [];
        array_pop($points);

        return $points === [] ? throw new InvalidArgumentException('A closed path without points.') : new self($points, true);
    }

    /** It as a line of the standard: of a closed one the first point is also the last. */
    public function geometry(): Geometry
    {
        return Geometry::lineString($this->closed ? [...$this->points, $this->points[0]] : $this->points);
    }

    public function text(): string
    {
        return self::write($this->points);
    }

    /** As PostgreSQL writes it: [(0,0),(4,0)] open, ((0,0),(4,0)) closed. */
    public function __toString(): string
    {
        return ($this->closed ? '(' : '[') . self::pairs($this->points) . ($this->closed ? ')' : ']');
    }
}
