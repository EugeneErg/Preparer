<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Enum\Dimension;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\Equals;
use EugeneErg\Preparer\Expression\Function\In;
use EugeneErg\Preparer\Expression\Function\NotEquals;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Geometry;
use EugeneErg\Preparer\Schema\ColumnType;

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

        return new self(new Call(Func::GeometryValue, SqlType::Geometry, $value->dimension === Dimension::XY ? null : $value->dimension->value, new Literal($value->wkb(), SqlType::String), new Literal($value->srid, SqlType::Integer)));
    }

    /**
     * Two figures as one type (docs/geometry.md): two points of a plane as PostgreSQL's own points, no PostGIS
     * needed; such a point with any other figure — both as figures of the standard.
     *
     * @return array{Expression, Expression}
     */
    public static function unify(Expression $a, Expression $b): array
    {
        if ($a->sqlType() !== SqlType::Point && $b->sqlType() !== SqlType::Point) {
            return [$a, $b];
        }

        [$p, $q] = [self::asPoint($a), self::asPoint($b)];

        return $p !== null && $q !== null ? [$p, $q] : [self::asFigure($a), self::asFigure($b)];
    }

    /** The expression as a point of a plane where it is known to be one: such a column, a value POINT(x y). */
    public static function asPoint(Expression $e): ?Expression
    {
        if ($e->sqlType() === SqlType::Point) {
            return $e;
        }

        $value = self::literal($e);

        return $value !== null && $value->type === 'Point' && $value->srid === 0 && $value->dimension === Dimension::XY && $value->coordinates !== []
            ? new Call(Func::PointValue, SqlType::Point, null, ...array_map(
                static fn (mixed $n): Literal => new Literal(Geometry::text(is_numeric($n) ? (float) $n : 0.0), SqlType::String),
                $value->coordinates,
            ))
            : null;
    }

    /** A point of a plane, a figure of a plane as a figure of the standard: what other figures meet. */
    public static function asFigure(Expression $e): Expression
    {
        return match ($e->sqlType()) {
            SqlType::Point => new Call(Func::PointToGeometry, SqlType::Geometry, null, $e),
            SqlType::SolidPolygon, SqlType::Path, SqlType::Segment, SqlType::Box => new Call(Func::PlaneToGeometry, SqlType::Geometry, $e->sqlType()->value, $e),
            default => $e,
        };
    }

    /** What goes into a column of $type: a point, another figure of a plane into theirs, any figure into the others. */
    public static function into(ColumnType $column, Expression $e): Expression
    {
        $type = $column->sqlType();

        if ($type === SqlType::Geometry) {
            $of = self::dimensionOf($e);

            // PostGIS refuses it too; seen before the query where it is known
            if ($of !== null && $of !== Dimension::Any && $column->dimension !== Dimension::Any && $of !== $column->dimension) {
                throw new \InvalidArgumentException(sprintf('A figure %s into a column of figures %s (docs/geometry.md).', $of->value, $column->dimension->value));
            }

            return self::asFigure($e);
        }

        if ($e->sqlType() === $type || !$e->sqlType()->isFigure()) {
            return $e;
        }

        $value = self::literal($e);

        if ($type !== SqlType::Point) {
            // a figure of the database may be no such one, and what does not fit (holes) would be lost silently
            return $value === null
                ? throw new \InvalidArgumentException(sprintf('A column of %s takes no figure of another type from the database: it may not fit (docs/geometry.md).', $type->value))
                : PlaneFigureType::ofGeometry($type, $value)->expression;
        }

        if ($e->sqlType() !== SqlType::Geometry) {
            throw new \InvalidArgumentException(sprintf('A column of points takes no %s (docs/geometry.md).', $e->sqlType()->value));
        }

        return self::asPoint($e) ?? ($value === null
            ? throw new \InvalidArgumentException('A figure of the database may be no point of a plane: say it is one — ->to(Column::point()), CAST(x AS point); another one then fails (docs/geometry.md).')
            : throw new \InvalidArgumentException(sprintf('A column of points of a plane (SRID 0) takes POINT(x y), not %s (docs/geometry.md).', $value)));
    }

    /** A figure made a point of a plane: ->to(Column::point()); one that is none, a height or an SRID fail, nothing is dropped. */
    public static function toPoint(Expression $e): Expression
    {
        return self::asPoint($e) ?? (self::literal($e) === null && $e->sqlType() === SqlType::Geometry
            ? new Call(Func::GeometryToPoint, SqlType::Point, null, $e)
            : self::into(ColumnType::point(), $e));
    }

    /** What the points of an expression hold, where it is known before the query runs; null where it is not. */
    public static function dimensionOf(Expression $e): ?Dimension
    {
        return match (true) {
            $e->sqlType() !== SqlType::Geometry => Dimension::XY, // figures of a plane
            $e instanceof Field => $e->columnType()?->dimension,
            $e instanceof Call && in_array($e->fn, [Func::PointToGeometry, Func::PlaneToGeometry, Func::GeoFlat], true) => Dimension::XY,
            $e instanceof Call && in_array($e->fn, [Func::GeometryValue, Func::GeoAs], true) => Dimension::from($e->option ?? 'XY'),
            default => null,
        };
    }

    /** Figures of two known dimensions are never the same one: an error, not a silent false. */
    public static function comparable(Expression $a, Expression $b): void
    {
        [$p, $q] = [self::dimensionOf($a), self::dimensionOf($b)];

        if ($p !== null && $q !== null && $p !== Dimension::Any && $q !== Dimension::Any && $p !== $q) {
            throw new \InvalidArgumentException(sprintf('A figure %s is never the same as one %s (docs/geometry.md).', $p->value, $q->value));
        }
    }

    /**
     * This figure, said to be of a dimension: a column of any (Column::geometry()) has a height only so —
     * $t->shape->as(Dimension::XYZ)->z(). A row of another dimension then fails.
     */
    public function as(Dimension $dimension): self
    {
        $known = self::dimensionOf($this->expression);

        if ($dimension === Dimension::Any || $known === $dimension) {
            return $this;
        }

        return $known === null || $known === Dimension::Any
            ? new self(new Call(Func::GeoAs, SqlType::Geometry, $dimension->value, $this->expression))
            : throw new \InvalidArgumentException(sprintf('This figure is %s, not %s (docs/geometry.md).', $known->value, $dimension->value));
    }

    /** The height of a point: of a figure known to have one — by its column, or as(Dimension::XYZ). PostGIS only. */
    public function z(): NumericType
    {
        $this->needs('a height', static fn (Dimension $d): bool => $d->hasZ(), $this->expression);

        return $this->measure(Func::GeoZ, SqlType::Float);
    }

    /** The measure of a point: of a figure known to have one — by its column, or as(Dimension::XYM). PostGIS only. */
    public function m(): NumericType
    {
        $this->needs('a measure', static fn (Dimension $d): bool => $d->hasM(), $this->expression);

        return $this->measure(Func::GeoM, SqlType::Float);
    }

    /** The distance on a plane with the height counted; distance() is by x and y alone. Both figures have one. PostGIS only. */
    public function distance3d(self|Geometry|string $other): NumericType
    {
        $other = $other instanceof self ? $other : self::value($other);
        $this->needs('a height', static fn (Dimension $d): bool => $d->hasZ(), $this->expression, $other->expression);

        if ($this->knownSrid() === 4326 || $other->knownSrid() === 4326) {
            throw new \InvalidArgumentException('On the Earth (SRID 4326) PostGIS has no distance with a height: distance() is along the ground, z() the height (docs/geometry.md).');
        }

        return $this->measure(Func::GeoDistance3d, SqlType::Float, $other);
    }

    /** @param \Closure(Dimension): bool $has */
    private function needs(string $what, \Closure $has, Expression ...$figures): void
    {
        foreach ($figures as $figure) {
            $known = self::dimensionOf($figure);

            if ($known === null || $known === Dimension::Any) {
                throw new PlacementException(PlacementError::TypeUnknown, sprintf('Whether the figure has %s is not known: ->as(Dimension::…) says it.', $what));
            }

            if (!$has($known)) {
                throw new \InvalidArgumentException(sprintf('A figure %s has not %s (docs/geometry.md).', $known->value, $what));
            }
        }
    }

    /** The PHP figure an expression is, null for one of the database. */
    private static function literal(Expression $e): ?Geometry
    {
        [$wkb, $srid] = $e instanceof Call && $e->fn === Func::GeometryValue ? $e->arguments->toArray() + [null, null] : [null, null];

        return $wkb instanceof Literal && is_string($wkb->value) && $srid instanceof Literal && is_int($srid->value)
            ? Geometry::fromDatabase($srid->value === 0 ? $wkb->value : pack('V', $srid->value) . hex2bin($wkb->value))
            : null;
    }

    /** The same figure: point for point, in the same order and SRID. A string is WKT. */
    public function equals(AbstractType|Geometry|int|float|string|bool|\DateTimeInterface $value): BooleanType
    {
        return new BooleanType(new Equals(...$this->pair($value)));
    }

    public function notEquals(AbstractType|Geometry|int|float|string|bool|\DateTimeInterface $value): BooleanType
    {
        return new BooleanType(new NotEquals(...$this->pair($value)));
    }

    /** The distance: on the Earth (SRID 4326) in metres along the ellipsoid, on a plane in its units. */
    public function distance(self|PlaneFigureType|Geometry|\EugeneErg\Preparer\PlaneFigure|string $other): NumericType
    {
        return $this->measure(Func::GeoDistance, SqlType::Float, $other);
    }

    /**
     * The distance in metres on a sphere of radius 6 371 008.7714 m — the same to a millimetre in both
     * databases, up to 0.5% off the Earth (docs/geometry.md). Points only (MySQL); on the Earth only.
     */
    public function sphereDistance(self|PlaneFigureType|Geometry|\EugeneErg\Preparer\PlaneFigure|string $other): NumericType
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
        // PostGIS counts the height in a length on the Earth, and in no other measure: x and y alone, as distance()
        return self::dimensionOf($this->expression) === Dimension::XY
            ? $this->measure(Func::GeoLength, SqlType::Float)
            : (new self(new Call(Func::GeoFlat, SqlType::Geometry, null, self::bare($this->expression))))->measure(Func::GeoLength, SqlType::Float);
    }

    /** Whether the other is inside this one: none of it outside, some of it past the boundary. */
    public function contains(self|PlaneFigureType|Geometry|\EugeneErg\Preparer\PlaneFigure|string $other): BooleanType
    {
        return new BooleanType($this->measure(Func::GeoContains, SqlType::Boolean, $other)->expression);
    }

    /** Whether this one is inside the other: other->contains(this). */
    public function within(self|PlaneFigureType|Geometry|\EugeneErg\Preparer\PlaneFigure|string $other): BooleanType
    {
        $other = $this->figure($other);

        return $other instanceof self ? $other->contains($this) : throw new \InvalidArgumentException('A figure is within a figure.');
    }

    /** Whether they have a point in common. */
    public function intersects(self|PlaneFigureType|Geometry|\EugeneErg\Preparer\PlaneFigure|string $other): BooleanType
    {
        return new BooleanType($this->measure(Func::GeoIntersects, SqlType::Boolean, $other)->expression);
    }

    /**
     * Whether the other is no farther than $distance — metres on the Earth, as distance() measures; a spatial
     * index of this column serves it. On the Earth the other is a point (MySQL draws a circle around it).
     */
    public function withinDistance(self|PlaneFigureType|Geometry|\EugeneErg\Preparer\PlaneFigure|string $other, NumericType|int|float $distance): BooleanType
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

        if ($e->sqlType() === SqlType::Point || $e instanceof Call && $e->fn === Func::PlaneToGeometry) {
            return 0;
        }

        if ($e instanceof Field) {
            return $e->columnType()?->srid;
        }

        if ($e instanceof Call && in_array($e->fn, [Func::GeoAs, Func::GeoFlat], true)) {
            return (new self($e->arguments->toArray()[0]))->knownSrid();
        }

        if ($e instanceof Call && $e->fn === Func::GeometryValue) {
            $srid = $e->arguments->toArray()[1] ?? null;

            return $srid instanceof Literal && is_int($srid->value) ? $srid->value : null;
        }

        return null;
    }

    /** equals() with NULL as a value: NULL is the same as NULL. */
    public function same(AbstractType|Geometry|int|float|string|bool|\DateTimeInterface|null $value): BooleanType
    {
        return $value === null
            ? parent::same(null)
            : new BooleanType(new Call(Func::Same, SqlType::Boolean, null, ...$this->pair($value)));
    }

    /** NULL when it is that figure, otherwise it. */
    public function nullIf(AbstractType|Geometry|int|float|string|bool|\DateTimeInterface $value): static
    {
        [$a, $b] = $this->pair($value);

        return new static(new Call(Func::Nullif, $a->sqlType(), null, $a, $b));
    }

    /** One of these figures, as equals() compares. */
    public function in(AbstractType|Geometry|int|float|string|bool|\DateTimeInterface|\EugeneErg\Preparer\Query\SelectQuery ...$values): BooleanType
    {
        $values = array_values($values);

        if ($values === [] || $values[0] instanceof \EugeneErg\Preparer\Query\SelectQuery) {
            return parent::in(...array_filter($values, static fn (mixed $v): bool => $v instanceof \EugeneErg\Preparer\Query\SelectQuery));
        }

        $figures = array_map(fn (mixed $v): Expression => $v instanceof \EugeneErg\Preparer\Query\SelectQuery
            ? throw new \InvalidArgumentException('IN takes either one query or values.')
            : $this->figure($v)->expression, $values);
        array_map(fn (Expression $f) => self::comparable($this->expression, $f), $figures);
        $points = array_map(self::asPoint(...), $figures);
        $plane = $this->expression->sqlType() === SqlType::Point && !in_array(null, $points, true);

        return new BooleanType(new In(
            $plane ? $this->expression : self::asFigure($this->expression),
            ...($plane ? array_filter($points, static fn (?Expression $p): bool => $p !== null) : array_map(self::asFigure(...), $figures)),
        ));
    }

    /** Without as(): the column itself, for its index to serve. */
    private static function bare(Expression $e): Expression
    {
        return $e instanceof Call && $e->fn === Func::GeoAs ? $e->arguments->toArray()[0] : $e;
    }

    /** @return array{Expression, Expression} this and the other, to be compared */
    private function pair(AbstractType|Geometry|int|float|string|bool|\DateTimeInterface $value): array
    {
        $other = $this->figure($value)->expression;
        self::comparable($this->expression, $other);

        return self::unify($this->expression, $other);
    }

    private function measure(Func $fn, SqlType $type, self|PlaneFigureType|Geometry|\EugeneErg\Preparer\PlaneFigure|string|null $other = null): NumericType
    {
        $other = $other === null ? null : $this->figure($other);
        $srids = array_values(array_unique(array_filter([$this->knownSrid(), $other instanceof self ? $other->knownSrid() : null], static fn (?int $s): bool => $s !== null)));

        if (count($srids) > 1) {
            throw new \InvalidArgumentException(sprintf('Figures in SRIDs %s: one coordinate system for both (docs/geometry.md).', implode(' and ', $srids)));
        }

        $where = $srids === [] ? null : ($srids[0] === 4326 ? 'earth' : 'plane');
        $said = in_array($fn, [Func::GeoZ, Func::GeoM, Func::GeoDistance3d], true); // elsewhere the height does not matter
        $args = $other === null ? [$this->expression] : self::unify($this->expression, $other->expression);
        $args = $said ? $args : array_map(self::bare(...), $args);
        $where = $args[0]->sqlType() === SqlType::Point ? 'points' : $where;

        return new NumericType(new Call($fn, $type, $where, ...$args));
    }

    private function figure(AbstractType|Geometry|\EugeneErg\Preparer\PlaneFigure|int|float|string|bool|\DateTimeInterface $value): AbstractType
    {
        return match (true) {
            $value instanceof PointType => new self($value->expression), // unify() sees what it meets
            $value instanceof PlaneFigureType => $value->figure(),
            $value instanceof \EugeneErg\Preparer\PlaneFigure => self::value($value->geometry()),
            $value instanceof AbstractType => $value,
            $value instanceof Geometry, is_string($value) => self::value($value),
            default => throw new \InvalidArgumentException('A figure is compared with a figure: a Geometry or its WKT.'),
        };
    }
}
