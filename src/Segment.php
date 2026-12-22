<?php

declare(strict_types=1);

namespace EugeneErg\Preparer;

use InvalidArgumentException;

/** A segment (docs/geometry.md): two points on a plane and what is between them — PostgreSQL's lseg. */
final readonly class Segment implements PlaneFigure
{
    use PlanePoints;

    /**
     * @param array{float, float} $from
     * @param array{float, float} $to
     */
    private function __construct(public array $from, public array $to)
    {
    }

    /**
     * @param array{int|float, int|float} $from
     * @param array{int|float, int|float} $to
     */
    public static function of(array $from, array $to): self
    {
        return new self(...self::finite([$from, $to]));
    }

    /** From a line of the standard of two points on a plane. */
    public static function ofGeometry(Geometry $figure): self
    {
        if ($figure->type !== 'LineString' || $figure->srid !== 0 || count($figure->coordinates) !== 2) {
            throw new InvalidArgumentException(sprintf('A segment is a line of two points on a plane (SRID 0): not %s (docs/geometry.md).', $figure));
        }

        /** @var array{array{float, float}, array{float, float}} $points */
        $points = $figure->coordinates;

        return new self(...$points);
    }

    /** From what a database returns: PostgreSQL's [(0,0),(3,4)], MySQL's LINESTRING. */
    public static function fromDatabase(string $value): self
    {
        if (!str_starts_with($value, '[(')) {
            return self::ofGeometry(Geometry::fromDatabase($value));
        }

        $points = self::parse($value);

        return count($points) === 2 ? new self($points[0], $points[1]) : throw new InvalidArgumentException(sprintf('Not a segment: %s', $value));
    }

    /** @return array{array{float, float}, array{float, float}} */
    public function ends(): array
    {
        return [$this->from, $this->to];
    }

    public function geometry(): Geometry
    {
        return Geometry::lineString([$this->from, $this->to]);
    }

    public function text(): string
    {
        return self::write([$this->from, $this->to]);
    }

    /** As PostgreSQL writes it: [(0,0),(3,4)]. */
    public function __toString(): string
    {
        return '[' . self::pairs([$this->from, $this->to]) . ']';
    }
}
