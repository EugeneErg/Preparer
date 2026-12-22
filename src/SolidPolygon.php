<?php

declare(strict_types=1);

namespace EugeneErg\Preparer;

use InvalidArgumentException;

/**
 * A solid polygon (docs/geometry.md): one outline on a plane, no holes — PostgreSQL's polygon. Its vertices are
 * listed once each: the last is joined to the first by itself. A polygon that may have holes is a Geometry.
 */
final readonly class SolidPolygon implements PlaneFigure
{
    use PlanePoints;

    /** @param non-empty-list<array{float, float}> $vertices */
    private function __construct(public array $vertices)
    {
    }

    /**
     * From its vertices, three or more; the first repeated at the end is taken as the outline closed.
     *
     * @param array<array-key, array{int|float, int|float}> $vertices
     */
    public static function of(array $vertices): self
    {
        $list = self::finite($vertices);

        if (count($list) > 1 && $list[0] === $list[count($list) - 1]) {
            array_pop($list);
        }

        return count($list) >= 3 ? new self($list) : throw new InvalidArgumentException('A solid polygon has three vertices at least.');
    }

    /** From a standard polygon of a plane without holes. */
    public static function ofGeometry(Geometry $figure): self
    {
        $ring = $figure->coordinates[0] ?? null;

        if ($figure->type !== 'Polygon' || $figure->srid !== 0 || count($figure->coordinates) !== 1 || !is_array($ring)) {
            throw new InvalidArgumentException(sprintf('A solid polygon is one outline on a plane (SRID 0), without holes: not %s (docs/geometry.md).', $figure));
        }

        /** @var list<array{float, float}> $ring */
        return self::of($ring);
    }

    /** From what a database returns: PostgreSQL's text ((0,0),(4,0),(4,4)), its vertices as they are; MySQL's POLYGON. */
    public static function fromDatabase(string $value): self
    {
        return str_starts_with($value, '((') ? new self(self::parse($value)) : self::ofGeometry(Geometry::fromDatabase($value));
    }

    /** The same outline as a polygon of the standard: its ring closed. */
    public function geometry(): Geometry
    {
        return Geometry::polygon([[...$this->vertices, $this->vertices[0]]]);
    }

    public function text(): string
    {
        return self::write($this->vertices);
    }

    /** As PostgreSQL writes it: ((0,0),(4,0),(4,4)). */
    public function __toString(): string
    {
        return '(' . self::pairs($this->vertices) . ')';
    }
}
