<?php

declare(strict_types=1);

namespace EugeneErg\Preparer;

use InvalidArgumentException;

/** The points of a figure on a plane: checked, read from PostgreSQL's text, written (docs/geometry.md). */
trait PlanePoints
{
    /**
     * @param array<array-key, array{int|float, int|float}> $points
     * @return list<array{float, float}>
     */
    private static function finite(array $points): array
    {
        $list = [];

        foreach ($points as [$x, $y]) {
            $list[] = is_finite((float) $x) && is_finite((float) $y) ? [(float) $x, (float) $y] : throw new InvalidArgumentException('A coordinate is a finite number.');
        }

        return $list;
    }

    /** @return non-empty-list<array{float, float}> the points of ((0,0),(4,0)) or [(0,0),(4,0)], as they are */
    private static function parse(string $value): array
    {
        $number = static fn (string $n): float => match ($n) {
            'NaN' => NAN, 'Infinity' => INF, '-Infinity' => -INF,
            default => is_numeric($n) ? (float) $n : throw new InvalidArgumentException(sprintf('Not a coordinate: %s', $n)),
        };
        $points = [];

        foreach (explode('),(', substr($value, 2, -2)) as $point) {
            [$x, $y] = explode(',', $point) + [1 => ''];
            $points[] = [$number($x), $number($y)];
        }

        return $points;
    }

    /** @param list<array{float, float}> $points */
    private static function write(array $points): string
    {
        return implode(',', array_map(static fn (array $p): string => Geometry::text($p[0]) . ' ' . Geometry::text($p[1]), $points));
    }

    /** @param list<array{float, float}> $points PostgreSQL's (0,0),(4,0) */
    private static function pairs(array $points): string
    {
        return '(' . strtr(self::write($points), [',' => '),(', ' ' => ',']) . ')';
    }
}
