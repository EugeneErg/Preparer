<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

/**
 * What a point of a figure holds (docs/geometry.md): x and y; Z — a height; M — a measure of one's own (a time, a
 * distance along the way). Any — a column of figures of all of them. MySQL keeps x and y only.
 */
enum Dimension: string
{
    case XY = 'XY';
    case XYZ = 'XYZ';
    case XYM = 'XYM';
    case XYZM = 'XYZM';
    case Any = 'any';

    public static function of(bool $z, bool $m): self
    {
        return $z ? ($m ? self::XYZM : self::XYZ) : ($m ? self::XYM : self::XY);
    }

    public function hasZ(): bool
    {
        return $this === self::XYZ || $this === self::XYZM;
    }

    public function hasM(): bool
    {
        return $this === self::XYM || $this === self::XYZM;
    }

    /** '', 'Z', 'M' or 'ZM', as WKT and PostGIS's types write it. */
    public function suffix(): string
    {
        return $this === self::Any ? '' : substr($this->value, 2);
    }

    /** How many numbers a point is. */
    public function size(): int
    {
        return $this === self::Any ? throw new \LogicException('Any is of no one size.') : strlen($this->value);
    }
}
