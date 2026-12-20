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

    /** The distance: on the Earth (SRID 4326) in metres along the ellipsoid, on a plane in its units. */
    public function distance(self|Geometry|string $other): NumericType
    {
        return $this->measure(Func::GeoDistance, SqlType::Float, $other);
    }

    /**
     * The distance in metres on a sphere of radius 6 371 008.7714 m — the same to a millimetre in both
     * databases, up to 0.5% off the Earth (docs/geometry.md). Points only (MySQL); on the Earth only.
     */
    public function sphereDistance(self|Geometry|string $other): NumericType
    {
        return $this->measure(Func::GeoSphereDistance, SqlType::Float, $other);
    }

    /** The area: on the Earth in square metres, on a plane in its units; 0 for what is no polygon. */
    public function area(): NumericType
    {
        return $this->measure(Func::GeoArea, SqlType::Float);
    }

    /** The length of a line: on the Earth in metres, on a plane in its units; 0 for a point or a polygon. */
    public function length(): NumericType
    {
        return $this->measure(Func::GeoLength, SqlType::Float);
    }

    /** Whether the other is inside this one: none of it outside, some of it past the boundary. */
    public function contains(self|Geometry|string $other): BooleanType
    {
        return new BooleanType($this->measure(Func::GeoContains, SqlType::Boolean, $other)->expression);
    }

    /** Whether this one is inside the other: other->contains(this). */
    public function within(self|Geometry|string $other): BooleanType
    {
        $other = $this->figure($other);

        return $other instanceof self ? $other->contains($this) : throw new \InvalidArgumentException('A figure is within a figure.');
    }

    /** Whether they have a point in common. */
    public function intersects(self|Geometry|string $other): BooleanType
    {
        return new BooleanType($this->measure(Func::GeoIntersects, SqlType::Boolean, $other)->expression);
    }

    /**
     * Whether the other is no farther than $distance — metres on the Earth, as distance() measures; a spatial
     * index of this column serves it. On the Earth the other is a point (MySQL draws a circle around it).
     */
    public function withinDistance(self|Geometry|string $other, NumericType|int|float $distance): BooleanType
    {
        $call = $this->measure(Func::GeoWithinDistance, SqlType::Boolean, $other)->expression;

        if (!$call instanceof Call) {
            throw new \LogicException('A measure is a call.');
        }

        $distance = $distance instanceof NumericType ? $distance->expression : new Literal($distance);

        return new BooleanType(new Call(Func::GeoWithinDistance, SqlType::Boolean, $call->option, ...[...$call->arguments->toArray(), $distance]));
    }

    /** x of a point; on the Earth its longitude (MySQL's ST_X there is the latitude). */
    public function x(): NumericType
    {
        return $this->measure(Func::GeoX, SqlType::Float);
    }

    /** y of a point; on the Earth its latitude. */
    public function y(): NumericType
    {
        return $this->measure(Func::GeoY, SqlType::Float);
    }

    /** Its coordinate system. */
    public function srid(): NumericType
    {
        return $this->measure(Func::GeoSrid, SqlType::Integer);
    }

    /**
     * The SRID where it is known before the query runs: a column of one, a value. 4326 is the Earth.
     */
    public function knownSrid(): ?int
    {
        $e = $this->expression;

        if ($e instanceof \EugeneErg\Preparer\Expression\Field && $e->source instanceof \EugeneErg\Preparer\Source\Table) {
            return ($e->source->getColumns()[$e->name] ?? null)?->type->srid;
        }

        if ($e instanceof Call && $e->fn === Func::GeometryValue) {
            $srid = $e->arguments->toArray()[1] ?? null;

            return $srid instanceof Literal && is_int($srid->value) ? $srid->value : null;
        }

        return null;
    }

    private function measure(Func $fn, SqlType $type, self|Geometry|string|null $other = null): NumericType
    {
        $other = $other === null ? null : $this->figure($other);
        $srids = array_values(array_unique(array_filter([$this->knownSrid(), $other instanceof self ? $other->knownSrid() : null], static fn (?int $s): bool => $s !== null)));

        if (count($srids) > 1) {
            throw new \InvalidArgumentException(sprintf('Figures in SRIDs %s: one coordinate system for both (docs/geometry.md).', implode(' and ', $srids)));
        }

        $where = $srids === [] ? null : ($srids[0] === 4326 ? 'earth' : 'plane');
        $args = $other === null ? [$this->expression] : [$this->expression, $other->expression];

        return new NumericType(new Call($fn, $type, $where, ...$args));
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
