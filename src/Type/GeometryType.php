<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Geometry;

/**
 * A figure of SQL/MM Spatial (docs/geometry.md): PostGIS's geometry in PostgreSQL, MySQL's own. = is the
 * same figure, point for point in the same order, in the same SRID; there is no order of figures (E15).
 */
final readonly class GeometryType extends AbstractType
{
    /** A PHP figure as a value: its WKB and SRID, x before y in both databases. */
    public static function value(Geometry|string $value): self
    {
        $value = $value instanceof Geometry ? $value : Geometry::of($value);

        return new self(new Call(Func::GeometryValue, SqlType::Geometry, null, new Literal($value->wkb(), SqlType::String), new Literal($value->srid, SqlType::Integer)));
    }

    /** The same figure: point for point, in the same order and SRID. A string is WKT. */
    public function equals(AbstractType|Geometry|int|float|string|bool|\DateTimeInterface $value): BooleanType
    {
        return parent::equals($this->figure($value));
    }

    public function notEquals(AbstractType|Geometry|int|float|string|bool|\DateTimeInterface $value): BooleanType
    {
        return parent::notEquals($this->figure($value));
    }

    private function figure(AbstractType|Geometry|int|float|string|bool|\DateTimeInterface $value): AbstractType
    {
        return match (true) {
            $value instanceof AbstractType => $value,
            $value instanceof Geometry, is_string($value) => self::value($value),
            default => throw new \InvalidArgumentException('A figure is compared with a figure: a Geometry or its WKT.'),
        };
    }
}
