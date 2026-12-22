<?php

declare(strict_types=1);

namespace EugeneErg\Preparer;

use InvalidArgumentException;

/**
 * A box (docs/geometry.md): a rectangle on a plane with its sides along the axes — PostgreSQL's box. Kept by its
 * lower left corner and its upper right one, whichever two opposite corners it is made of.
 */
final readonly class Box implements PlaneFigure
{
    use PlanePoints;

    /**
     * @param array{float, float} $min the least x and y
     * @param array{float, float} $max the greatest x and y
     */
    private function __construct(public array $min, public array $max)
    {
    }

    /**
     * Of two opposite corners.
     *
     * @param array{int|float, int|float} $corner
     * @param array{int|float, int|float} $opposite
     */
    public static function of(array $corner, array $opposite): self
    {
        [$a, $b] = self::finite([$corner, $opposite]);

        return $a[0] !== $b[0] && $a[1] !== $b[1] ? self::ordered($a, $b) : throw new InvalidArgumentException('A box has a width and a height.');
    }

    /** From a rectangle of the standard along the axes on a plane, from whichever corner and way around. */
    public static function ofGeometry(Geometry $figure): self
    {
        $ring = $figure->type === 'Polygon' && $figure->srid === 0 && count($figure->coordinates) === 1 ? $figure->coordinates[0] : null;

        if (is_array($ring) && count($ring) === 5) {
            /** @var list<array{float, float}> $ring */
            $box = $ring[0][0] !== $ring[2][0] && $ring[0][1] !== $ring[2][1] ? self::ordered($ring[0], $ring[2]) : null;
            $between = [$ring[1], $ring[3]];

            // the other two corners share a coordinate with each of the first two
            if ($box !== null && in_array($between, [
                [[$ring[0][0], $ring[2][1]], [$ring[2][0], $ring[0][1]]],
                [[$ring[2][0], $ring[0][1]], [$ring[0][0], $ring[2][1]]],
            ], true)) {
                return $box;
            }
        }

        throw new InvalidArgumentException(sprintf('A box is a rectangle along the axes on a plane (SRID 0): not %s (docs/geometry.md).', $figure));
    }

    /** From what a database returns: PostgreSQL's (4,5),(0,0), also one of no width; MySQL's POLYGON. */
    public static function fromDatabase(string $value): self
    {
        if (!str_starts_with($value, '(')) {
            return self::ofGeometry(Geometry::fromDatabase($value));
        }

        $points = self::parse('(' . $value . ')');

        return count($points) === 2 ? self::ordered($points[0], $points[1]) : throw new InvalidArgumentException(sprintf('Not a box: %s', $value));
    }

    /** The rectangle as a polygon of the standard: from its lower left corner, counterclockwise. */
    public function geometry(): Geometry
    {
        return Geometry::polygon([[...$this->corners(), $this->min]]);
    }

    public function text(): string
    {
        return self::write($this->corners());
    }

    /** As PostgreSQL writes it: (4,5),(0,0). */
    public function __toString(): string
    {
        return self::pairs([$this->max, $this->min]);
    }

    /** @return list<array{float, float}> */
    private function corners(): array
    {
        return [$this->min, [$this->max[0], $this->min[1]], $this->max, [$this->min[0], $this->max[1]]];
    }

    /**
     * @param array{float, float} $a
     * @param array{float, float} $b
     */
    private static function ordered(array $a, array $b): self
    {
        return new self([min($a[0], $b[0]), min($a[1], $b[1])], [max($a[0], $b[0]), max($a[1], $b[1])]);
    }
}
