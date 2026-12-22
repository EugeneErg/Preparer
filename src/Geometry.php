<?php

declare(strict_types=1);

namespace EugeneErg\Preparer;

use EugeneErg\Preparer\Enum\Dimension;
use InvalidArgumentException;

/**
 * A figure of SQL/MM Spatial (docs/geometry.md): a point, a line, a polygon, several of one of them, or a
 * collection. A point is x and y — on the Earth (SRID 4326) longitude and latitude, in this order in both
 * databases — and, in PostGIS, a height (Z) and a measure (M): $dimension, one for the whole figure.
 * $srid: its coordinate system, 0 — a plane of no particular one.
 */
final readonly class Geometry implements \Stringable
{
    public const TYPES = [1 => 'Point', 2 => 'LineString', 3 => 'Polygon', 4 => 'MultiPoint', 5 => 'MultiLineString', 6 => 'MultiPolygon', 7 => 'GeometryCollection'];

    /**
     * @param value-of<self::TYPES> $type
     * @param list<mixed> $coordinates a point [x, y], [x, y, z]…; a line a list of points; a polygon a list of rings
     *        (the outer one first, each closed); Multi… a list of those; a collection — empty, see $parts
     * @param list<self> $parts the figures of a collection
     */
    private function __construct(public string $type, public array $coordinates, public int $srid = 0, public array $parts = [], public Dimension $dimension = Dimension::XY)
    {
    }

    /** @param float|null $z its height, @param float|null $m its measure: PostGIS only */
    public static function point(float $x, float $y, int $srid = 0, ?float $z = null, ?float $m = null): self
    {
        $numbers = array_values(array_filter([$x, $y, $z, $m], static fn (?float $n): bool => $n !== null));

        return self::earth(new self('Point', array_map(static fn (float $n): float => self::number($n), $numbers), $srid, [], Dimension::of($z !== null, $m !== null)));
    }

    /** x of a point; on the Earth its longitude. */
    public function x(): ?float
    {
        return $this->coordinate(0);
    }

    /** y of a point; on the Earth its latitude. */
    public function y(): ?float
    {
        return $this->coordinate(1);
    }

    /** The height of a point, null for one without it. */
    public function z(): ?float
    {
        return $this->dimension->hasZ() ? $this->coordinate(2) : null;
    }

    /** The measure of a point, null for one without it. */
    public function m(): ?float
    {
        return $this->dimension->hasM() ? $this->coordinate($this->dimension->size() - 1) : null;
    }

    private function coordinate(int $i): ?float
    {
        $n = $this->type === 'Point' ? $this->coordinates[$i] ?? null : throw new InvalidArgumentException(sprintf('Coordinates of a point, not of a %s: see $coordinates.', $this->type));

        return is_float($n) ? $n : null;
    }

    /**
     * @param list<list<float>> $points
     * @param Dimension|null $dimension what the numbers past x and y are: by their count when null — 3 are x, y, z
     */
    public static function lineString(array $points, int $srid = 0, ?Dimension $dimension = null): self
    {
        $dimension ??= self::counted($points);

        return self::earth(new self('LineString', self::points($points, 2, $dimension), $srid, [], $dimension));
    }

    /**
     * @param list<list<list<float>>> $rings the outer ring first, then the holes; each closed
     * @param Dimension|null $dimension what the numbers past x and y are: by their count when null — 3 are x, y, z
     */
    public static function polygon(array $rings, int $srid = 0, ?Dimension $dimension = null): self
    {
        $dimension ??= self::counted($rings);

        return self::earth(new self('Polygon', self::rings($rings, $dimension), $srid, [], $dimension));
    }

    /**
     * @param list<list<float>> $points
     * @param Dimension|null $dimension what the numbers past x and y are: by their count when null — 3 are x, y, z
     */
    public static function multiPoint(array $points, int $srid = 0, ?Dimension $dimension = null): self
    {
        $dimension ??= self::counted($points);

        return self::earth(new self('MultiPoint', self::points($points, 0, $dimension), $srid, [], $dimension));
    }

    /**
     * @param list<list<list<float>>> $lines
     * @param Dimension|null $dimension what the numbers past x and y are: by their count when null — 3 are x, y, z
     */
    public static function multiLineString(array $lines, int $srid = 0, ?Dimension $dimension = null): self
    {
        $dimension ??= self::counted($lines);

        return self::earth(new self('MultiLineString', array_map(static fn (array $l): array => self::points($l, 2, $dimension), $lines), $srid, [], $dimension));
    }

    /**
     * @param list<list<list<list<float>>>> $polygons
     * @param Dimension|null $dimension what the numbers past x and y are: by their count when null — 3 are x, y, z
     */
    public static function multiPolygon(array $polygons, int $srid = 0, ?Dimension $dimension = null): self
    {
        $dimension ??= self::counted($polygons);

        return self::earth(new self('MultiPolygon', array_map(static fn (array $p): array => self::rings($p, $dimension), $polygons), $srid, [], $dimension));
    }

    /** @param list<self> $parts of the same SRID */
    public static function collection(array $parts, int $srid = 0): self
    {
        $dimension = $parts[0]->dimension ?? Dimension::XY;

        foreach ($parts as $part) {
            if ($part->dimension !== $dimension) {
                throw new InvalidArgumentException(sprintf('A collection of figures %s and %s: one dimension for all.', $dimension->value, $part->dimension->value));
            }

            if ($part->srid !== $srid && $part->srid !== 0) {
                throw new InvalidArgumentException(sprintf('A collection in SRID %d of a figure in SRID %d.', $srid, $part->srid));
            }
        }

        return self::earth(new self('GeometryCollection', [], $srid, array_map(static fn (self $p): self => new self($p->type, $p->coordinates, $srid, $p->parts, $p->dimension), $parts), $dimension));
    }

    /** From WKT, the standard's text: POINT(1 2), POLYGON((0 0, 4 0, 4 4, 0 0)); 'SRID=4326;…' too. */
    public static function of(string $wkt, int $srid = 0): self
    {
        if (preg_match('/^\s*SRID=(\d+);(.*)$/is', $wkt, $m) === 1) {
            [$srid, $wkt] = [(int) $m[1], $m[2]];
        }

        $at = 0;
        $geometry = self::readWkt($wkt, $at, $srid);

        return trim(substr($wkt, $at)) === '' ? $geometry : throw new InvalidArgumentException(sprintf('Not WKT: %s', $wkt));
    }

    /**
     * From what a database returns: PostgreSQL's EWKB as hex text, MySQL's SRID (4 bytes) and WKB.
     */
    public static function fromDatabase(string $value): self
    {
        if ($value !== '' && strlen($value) % 2 === 0 && ctype_xdigit($value)) {
            $at = 0;

            return self::readWkb((string) hex2bin($value), $at, null);
        }

        $srid = unpack('V', substr($value, 0, 4));
        $at = 4;

        return self::readWkb($value, $at, is_array($srid) ? (int) $srid[1] : 0);
    }

    /** WKB of it, little-endian, as hex: what the databases take with its SRID. */
    public function wkb(): string
    {
        return bin2hex($this->writeWkb());
    }

    /** WKT of it, without the SRID. */
    public function wkt(): string
    {
        $text = strtoupper($this->type) . ($this->dimension === Dimension::XY ? '' : ' ' . $this->dimension->suffix());
        $open = $this->dimension === Dimension::XY ? '' : ' ';

        if ($this->type === 'GeometryCollection') {
            return $text . ($this->parts === [] ? ' EMPTY' : $open . '(' . implode(', ', array_map(static fn (self $p): string => $p->wkt(), $this->parts)) . ')');
        }

        if ($this->coordinates === []) {
            return $text . ' EMPTY';
        }

        $point = static fn (array $p): string => implode(' ', array_map(static fn (float $n): string => self::text($n), $p));
        $line = static fn (array $l): string => '(' . implode(', ', array_map($point, $l)) . ')';
        $polygon = static fn (array $rings): string => '(' . implode(', ', array_map($line, $rings)) . ')';

        return $text . $open . match ($this->type) {
            'Point' => '(' . $point($this->coordinates) . ')',
            'LineString', 'MultiPoint' => $line($this->coordinates),
            'Polygon', 'MultiLineString' => $polygon($this->coordinates),
            default => '(' . implode(', ', array_map($polygon, $this->coordinates)) . ')',
        };
    }

    /** SRID=4326;POINT(37.6 55.75), or the WKT alone in SRID 0. */
    public function __toString(): string
    {
        return ($this->srid === 0 ? '' : 'SRID=' . $this->srid . ';') . $this->wkt();
    }

    /**
     * On the Earth (SRID 4326) a longitude is within ±180, a latitude within ±90: MySQL refuses others, and
     * a column of ours in PostgreSQL keeps them by a CHECK (docs/geometry.md).
     */
    private static function earth(self $figure): self
    {
        if ($figure->srid !== 4326) {
            return $figure;
        }

        $coordinates = $figure->coordinates;
        array_walk_recursive($coordinates, static function (mixed $value, int|string $i): void {
            $limit = $i === 0 ? 180 : 90;

            if ($i < 2 && is_float($value) && abs($value) > $limit) {
                throw new InvalidArgumentException(sprintf('On the Earth (SRID 4326) a %s is within ±%d: %s (x is the longitude, y the latitude).', $i === 0 ? 'longitude' : 'latitude', $limit, $value));
            }
        });

        foreach ($figure->parts as $part) {
            self::earth($part);
        }

        return $figure;
    }

    private static function number(float $n): float
    {
        return is_finite($n) ? $n : throw new InvalidArgumentException('A coordinate is a finite number.');
    }

    /** A coordinate as text, every digit of it. */
    public static function text(float $n): string
    {
        // every digit of it: (string) would stop at the ini's precision, 14
        $text = is_finite($n) ? (string) json_encode($n) : (is_nan($n) ? 'NaN' : ($n > 0 ? 'Infinity' : '-Infinity'));

        if (stripos($text, 'e') === false || !is_finite($n)) {
            return $text;
        }

        $plain = rtrim(rtrim(sprintf('%.17F', $n), '0'), '.');

        return (float) $plain === $n ? $plain : $text;
    }

    /**
     * The dimension of a list of points, however deep, by the first of them.
     *
     * @param array<array-key, mixed> $points
     */
    private static function counted(array $points): Dimension
    {
        while (is_array($points[0] ?? null)) {
            $points = $points[0];
        }

        return match (count($points)) {
            3 => Dimension::XYZ,
            4 => Dimension::XYZM,
            default => Dimension::XY,
        };
    }

    /**
     * @param array<array-key, mixed> $points
     * @return list<list<float>>
     */
    private static function points(array $points, int $least, Dimension $dimension): array
    {
        $out = [];

        foreach ($points as $p) {
            if (!is_array($p) || count($p) !== $dimension->size()) {
                throw new InvalidArgumentException(sprintf('A point of this figure is [%s].', implode(', ', str_split(strtolower($dimension->value)))));
            }

            $out[] = array_map(static fn (mixed $n): float => is_numeric($n) ? self::number((float) $n) : throw new InvalidArgumentException('A coordinate is a number.'), array_values($p));
        }

        return count($out) >= $least || $out === [] ? $out : throw new InvalidArgumentException(sprintf('A line has %d points at least.', $least));
    }

    /**
     * @param array<array-key, mixed> $rings
     * @return list<list<list<float>>>
     */
    private static function rings(array $rings, Dimension $dimension): array
    {
        return array_map(static function (mixed $ring) use ($dimension): array {
            $points = self::points(is_array($ring) ? $ring : [], 4, $dimension);

            return $points[0] === $points[count($points) - 1] ? $points : throw new InvalidArgumentException('A ring is closed: its last point is its first.');
        }, array_values($rings));
    }

    private static function readWkt(string $wkt, int &$at, int $srid): self
    {
        if (preg_match('/\G\s*(POINT|LINESTRING|POLYGON|MULTIPOINT|MULTILINESTRING|MULTIPOLYGON|GEOMETRYCOLLECTION|GEOMCOLLECTION)\s*(ZM|Z|M)?\s*(EMPTY\b)?/i', $wkt, $m, 0, $at) !== 1) {
            throw new InvalidArgumentException(sprintf('Not WKT: %s', $wkt));
        }

        $at += strlen($m[0]);
        $type = self::TYPES[array_search(strtoupper($m[1]) === 'GEOMCOLLECTION' ? 'GEOMETRYCOLLECTION' : strtoupper($m[1]), array_map('strtoupper', self::TYPES), true) ?: 1];

        $suffix = strtoupper($m[2] ?? '');
        $dimension = $suffix === '' ? null : Dimension::of($suffix[0] === 'Z', str_ends_with($suffix, 'M'));

        if (($m[3] ?? '') !== '') {
            return new self($type, [], $srid, [], $dimension ?? Dimension::XY);
        }

        if ($type === 'GeometryCollection') {
            $parts = [];
            self::expect($wkt, $at, '(');

            do {
                $parts[] = self::readWkt($wkt, $at, $srid);
            } while (self::comma($wkt, $at));

            self::expect($wkt, $at, ')');
            $collection = self::collection($parts, $srid);

            return $dimension === null || $dimension === $collection->dimension
                ? $collection : throw new InvalidArgumentException(sprintf('Not WKT, a collection %s of figures %s: %s', $dimension->value, $collection->dimension->value, $wkt));
        }

        $depth = ['Point' => 0, 'LineString' => 1, 'MultiPoint' => 1, 'Polygon' => 2, 'MultiLineString' => 2, 'MultiPolygon' => 3][$type];
        $coordinates = self::readList($wkt, $at, $depth, $type === 'MultiPoint');

        return match ($type) {
            'Point' => self::earth(new self('Point', self::points([$coordinates], 0, $dimension ?? self::counted($coordinates))[0], $srid, [], $dimension ?? self::counted($coordinates))),
            'LineString' => self::lineString($coordinates, $srid, $dimension),
            'MultiPoint' => self::multiPoint($coordinates, $srid, $dimension),
            'Polygon' => self::polygon($coordinates, $srid, $dimension),
            'MultiLineString' => self::multiLineString($coordinates, $srid, $dimension),
            default => self::multiPolygon($coordinates, $srid, $dimension),
        };
    }

    /** @return list<mixed> */
    private static function readList(string $wkt, int &$at, int $depth, bool $loosePoints): array
    {
        self::expect($wkt, $at, '(');

        if ($depth === 0) {
            return self::readPoint($wkt, $at, ')');
        }

        $items = [];

        do {
            // MULTIPOINT(1 2, 3 4) as well as MULTIPOINT((1 2), (3 4))
            $items[] = $depth === 1 && ($loosePoints && preg_match('/\G\s*\(/', $wkt, $m, 0, $at) !== 1 || !$loosePoints)
                ? self::readPoint($wkt, $at, null)
                : self::readList($wkt, $at, $depth - 1, false);
        } while (self::comma($wkt, $at));

        self::expect($wkt, $at, ')');

        return $items;
    }

    /** @return list<float> */
    private static function readPoint(string $wkt, int &$at, ?string $close): array
    {
        if (preg_match('/\G\s*([-+]?[0-9.]+(?:[eE][-+]?\d+)?(?:\s+[-+]?[0-9.]+(?:[eE][-+]?\d+)?){1,3})/', $wkt, $m, 0, $at) !== 1) {
            throw new InvalidArgumentException(sprintf('Not WKT, a point of two to four numbers expected at %d: %s', $at, $wkt));
        }

        $at += strlen($m[0]);

        if ($close !== null) {
            self::expect($wkt, $at, $close);
        }

        return array_map(static fn (string $n): float => (float) $n, preg_split('/\s+/', trim($m[1])) ?: []);
    }

    private static function expect(string $wkt, int &$at, string $char): void
    {
        if (preg_match('/\G\s*' . preg_quote($char, '/') . '/', $wkt, $m, 0, $at) !== 1) {
            throw new InvalidArgumentException(sprintf('Not WKT, "%s" expected at %d: %s', $char, $at, $wkt));
        }

        $at += strlen($m[0]);
    }

    private static function comma(string $wkt, int &$at): bool
    {
        if (preg_match('/\G\s*,/', $wkt, $m, 0, $at) === 1) {
            $at += strlen($m[0]);

            return true;
        }

        return false;
    }

    private static function readWkb(string $bytes, int &$at, ?int $srid): self
    {
        $little = ord($bytes[$at] ?? "\x01") === 1;
        $at++;
        $uint = static function () use ($bytes, &$at, $little): int {
            $v = unpack($little ? 'V' : 'N', substr($bytes, $at, 4));
            $at += 4;

            return is_array($v) ? (int) $v[1] : 0;
        };
        $double = static function () use ($bytes, &$at, $little): float {
            $v = unpack($little ? 'e' : 'E', substr($bytes, $at, 8));
            $at += 8;

            return is_array($v) ? (float) $v[1] : 0.0;
        };
        $code = $uint();

        // EWKB: a flag for an SRID after the type, for Z and for M; the standard's WKB adds 1000 for Z, 2000 for M
        if (($code & 0x20000000) !== 0) {
            $srid = $uint();
        }

        $thousands = intdiv($code & 0xFFFF, 1000);
        $dimension = Dimension::of(($code & 0x80000000) !== 0 || $thousands === 1 || $thousands === 3, ($code & 0x40000000) !== 0 || $thousands >= 2);
        $size = $dimension->size();
        $srid ??= 0;
        $kind = ($code & 0xFFFF) % 1000;
        $type = self::TYPES[$kind] ?? throw new InvalidArgumentException(sprintf('No figure of WKB type %d.', $kind));
        $point = static fn (): array => array_map(static fn (): float => $double(), range(1, $size));
        $line = static function () use ($uint, $point): array {
            $points = [];

            for ($n = $uint(); $n > 0; $n--) {
                $points[] = $point();
            }

            return $points;
        };
        $rings = static function () use ($uint, $line): array {
            $rings = [];

            for ($n = $uint(); $n > 0; $n--) {
                $rings[] = $line();
            }

            return $rings;
        };

        if ($type === 'Point') {
            $p = $point();

            // an empty point is NaN NaN
            return new self($type, is_nan($p[0]) ? [] : $p, $srid, [], $dimension);
        }

        if (in_array($type, ['LineString', 'Polygon'], true)) {
            return new self($type, $type === 'LineString' ? $line() : $rings(), $srid, [], $dimension);
        }

        $parts = [];

        for ($n = $uint(); $n > 0; $n--) {
            $parts[] = self::readWkb($bytes, $at, $srid);
        }

        return $type === 'GeometryCollection'
            ? new self($type, [], $srid, $parts, $dimension)
            : new self($type, array_map(static fn (self $p): array => $p->coordinates, $parts), $srid, [], $dimension);
    }

    private function writeWkb(): string
    {
        $code = (int) array_search($this->type, self::TYPES, true) + ($this->dimension->hasZ() ? 1000 : 0) + ($this->dimension->hasM() ? 2000 : 0);
        $head = pack('CV', 1, $code);
        $point = static fn (array $p): string => pack(str_repeat('e', count($p)), ...$p);
        $line = static fn (array $l): string => pack('V', count($l)) . implode('', array_map($point, $l));
        $rings = static fn (array $r): string => pack('V', count($r)) . implode('', array_map($line, $r));

        return $head . match ($this->type) {
            'Point' => $this->coordinates === [] ? $point(array_fill(0, $this->dimension->size(), NAN)) : $point($this->coordinates),
            'LineString' => $line($this->coordinates),
            'Polygon' => $rings($this->coordinates),
            'GeometryCollection' => pack('V', count($this->parts)) . implode('', array_map(static fn (self $p): string => $p->writeWkb(), $this->parts)),
            default => pack('V', count($this->coordinates)) . implode('', array_map(
                fn (array $c): string => (new self((string) substr($this->type, 5), array_values($c), $this->srid, [], $this->dimension))->writeWkb(),
                $this->coordinates,
            )),
        };
    }
}
