<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Geometry;
use EugeneErg\Preparer\SolidPolygon;

/**
 * A solid polygon (docs/geometry.md): one outline on a plane, no holes — PostgreSQL's polygon, a POLYGON kept
 * without holes in MySQL. = is the same vertices in the same order. It measures and meets others as the
 * polygon of the standard it is, figure(): in PostgreSQL by PostGIS.
 */
final readonly class SolidPolygonType extends AbstractType
{
    public static function value(SolidPolygon|Geometry $value): self
    {
        $value = $value instanceof SolidPolygon ? $value : SolidPolygon::ofGeometry($value);

        return new self(new Call(Func::SolidValue, SqlType::SolidPolygon, null, new Literal($value->text(), SqlType::String)));
    }

    /** It as a polygon of the standard, in SRID 0. */
    public function figure(): GeometryType
    {
        return new GeometryType(GeometryType::asFigure($this->expression));
    }

    public function equals(AbstractType|SolidPolygon|int|float|string|bool|\DateTimeInterface $value): BooleanType
    {
        return parent::equals($this->solid($value));
    }

    public function notEquals(AbstractType|SolidPolygon|int|float|string|bool|\DateTimeInterface $value): BooleanType
    {
        return parent::notEquals($this->solid($value));
    }

    public function area(): NumericType
    {
        return $this->figure()->area();
    }

    /** Whether the other is inside: the outline itself is not, as the standard has it. */
    public function contains(self|GeometryType|SolidPolygon|Geometry|string $other): BooleanType
    {
        return $this->figure()->contains($other);
    }

    public function within(self|GeometryType|SolidPolygon|Geometry|string $other): BooleanType
    {
        return $this->figure()->within($other);
    }

    public function intersects(self|GeometryType|SolidPolygon|Geometry|string $other): BooleanType
    {
        return $this->figure()->intersects($other);
    }

    public function distance(self|GeometryType|SolidPolygon|Geometry|string $other): NumericType
    {
        return $this->figure()->distance($other);
    }

    public function withinDistance(self|GeometryType|SolidPolygon|Geometry|string $other, NumericType|int|float $distance): BooleanType
    {
        return $this->figure()->withinDistance($other, $distance);
    }

    private function solid(AbstractType|SolidPolygon|int|float|string|bool|\DateTimeInterface $value): AbstractType
    {
        return match (true) {
            $value instanceof SolidPolygon => self::value($value),
            $value instanceof self => $value,
            default => throw new \InvalidArgumentException('A solid polygon is compared with another: a SolidPolygon; with other figures — by figure() (docs/geometry.md).'),
        };
    }
}
