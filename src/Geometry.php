<?php

declare(strict_types=1);

namespace EugeneErg\Preparer;

use InvalidArgumentException;

/**
 * A figure of SQL/MM Spatial (docs/geometry.md): a point, a line, a polygon, several of one of them, or a
 * collection; flat, x and y — on the Earth (SRID 4326) longitude and latitude, in this order in both
 * databases. $srid: its coordinate system, 0 — a plane of no particular one.
 */
final readonly class Geometry implements \Stringable
{
    public const TYPES = [1 => 'Point', 2 => 'LineString', 3 => 'Polygon', 4 => 'MultiPoint', 5 => 'MultiLineString', 6 => 'MultiPolygon', 7 => 'GeometryCollection'];

    /**
     * @param value-of<self::TYPES> $type
     * @param list<mixed> $coordinates a point [x, y]; a line a list of points; a polygon a list of rings
     *        (the outer one first, each closed); Multi… a list of those; a collection — empty, see $parts
     * @param list<self> $parts the figures of a collection
     */
    private function __construct(public string $type, public array $coordinates, public int $srid = 0, public array $parts = [])
    {
    }

    public static function point(float $x, float $y, int $srid = 0): self
    {
        return self::earth(new self('Point', [self::number($x), self::number($y)], $srid));
    }

    /** @param list<array{float, float}> $points */
    public static function lineString(array $points, int $srid = 0): self
    {
        return self::earth(new self('LineString', self::points($points, 2), $srid));
    }

    /** @param list<list<array{float, float}>> $rings the outer ring first, then the holes; each closed */
    public static function polygon(array $rings, int $srid = 0): self
    {
        return self::earth(new self('Polygon', self::rings($rings), $srid));
    }

    /** @param list<array{float, float}> $points */
    public static function multiPoint(array $points, int $srid = 0): self
    {
        return self::earth(new self('MultiPoint', self::points($points, 0), $srid));
    }

    /** @param list<list<array{float, float}>> $lines */
    public static function multiLineString(array $lines, int $srid = 0): self
    {
        return self::earth(new self('MultiLineString', array_map(static fn (array $l): array => self::points($l, 2), $lines), $srid));
    }

    /** @param list<list<list<array{float, float}>>> $polygons */
    public static function multiPolygon(array $polygons, int $srid = 0): self
    {
        return self::earth(new self('MultiPolygon', array_map(self::rings(...), $polygons), $srid));
    }

    /** @param list<self> $parts of the same SRID */
    public static function collection(array $parts, int $srid = 0): self
    {
        foreach ($parts as $part) {
            if ($part->srid !== $srid && $part->srid !== 0) {
                throw new InvalidArgumentException(sprintf('A collection in SRID %d of a figure in SRID %d.', $srid, $part->srid));
            }
        }

        return self::earth(new self('GeometryCollection', [], $srid, array_map(static fn (self $p): self => new self($p->type, $p->coordinates, $srid, $p->parts), $parts)));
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
     * From what a database returns: PostgreSQL's EWKB as hex text or its own point's text, MySQL's SRID
     * (4 bytes) and WKB.
     */
    public static function fromDatabase(string $value): self
    {
        if ($value !== '' && strlen($value) % 2 === 0 && ctype_xdigit($value)) {
            $at = 0;

            return self::readWkb((string) hex2bin($value), $at, null);
        }

        // PostgreSQL's own point, of a plane: (1,2)
        if (preg_match('/^\(([^,()]+),([^,()]+)\)$/', $value, $m) === 1) {
            $number = static fn (string $n): float => match ($n) {
                'NaN' => NAN, 'Infinity' => INF, '-Infinity' => -INF,
                default => is_numeric($n) ? (float) $n : throw new InvalidArgumentException(sprintf('Not a coordinate: %s', $n)),
            };

            return new self('Point', [$number($m[1]), $number($m[2])]);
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
        $text = strtoupper($this->type);

        if ($this->type === 'GeometryCollection') {
            return $text . ($this->parts === [] ? ' EMPTY' : '(' . implode(', ', array_map(static fn (self $p): string => $p->wkt(), $this->parts)) . ')');
        }

        if ($this->coordinates === []) {
            return $text . ' EMPTY';
        }

        $point = static fn (array $p): string => self::text($p[0]) . ' ' . self::text($p[1]);
        $line = static fn (array $l): string => '(' . implode(', ', array_map($point, $l)) . ')';
        $polygon = static fn (array $rings): string => '(' . implode(', ', array_map($line, $rings)) . ')';

        return $text . match ($this->type) {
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

            if (is_float($value) && abs($value) > $limit) {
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
     * @param array<array-key, mixed> $points
     * @return list<array{float, float}>
     */
    private static function points(array $points, int $least): array
    {
        $out = [];

        foreach ($points as $p) {
            if (!is_array($p) || count($p) !== 2 || !is_numeric($p[0] ?? null) || !is_numeric($p[1] ?? null)) {
                throw new InvalidArgumentException('A point is [x, y].');
            }

            $out[] = [self::number((float) $p[0]), self::number((float) $p[1])];
        }

        return count($out) >= $least || $out === [] ? $out : throw new InvalidArgumentException(sprintf('A line has %d points at least.', $least));
    }

    /**
     * @param array<array-key, mixed> $rings
     * @return list<list<array{float, float}>>
     */
    private static function rings(array $rings): array
    {
        return array_map(static function (mixed $ring): array {
            $points = self::points(is_array($ring) ? $ring : [], 4);

            return $points[0] === $points[count($points) - 1] ? $points : throw new InvalidArgumentException('A ring is closed: its last point is its first.');
        }, array_values($rings));
    }

    private static function readWkt(string $wkt, int &$at, int $srid): self
    {
        if (preg_match('/\G\s*(POINT|LINESTRING|POLYGON|MULTIPOINT|MULTILINESTRING|MULTIPOLYGON|GEOMETRYCOLLECTION|GEOMCOLLECTION)\s*(EMPTY\b)?/i', $wkt, $m, 0, $at) !== 1) {
            throw new InvalidArgumentException(sprintf('Not WKT: %s', $wkt));
        }

        $at += strlen($m[0]);
        $type = self::TYPES[array_search(strtoupper($m[1]) === 'GEOMCOLLECTION' ? 'GEOMETRYCOLLECTION' : strtoupper($m[1]), array_map('strtoupper', self::TYPES), true) ?: 1];

        if (($m[2] ?? '') !== '') {
            return new self($type, [], $srid);
        }

        if ($type === 'GeometryCollection') {
            $parts = [];
            self::expect($wkt, $at, '(');

            do {
                $parts[] = self::readWkt($wkt, $at, $srid);
            } while (self::comma($wkt, $at));

            self::expect($wkt, $at, ')');

            return new self($type, [], $srid, $parts);
        }

        $depth = ['Point' => 0, 'LineString' => 1, 'MultiPoint' => 1, 'Polygon' => 2, 'MultiLineString' => 2, 'MultiPolygon' => 3][$type];
        $coordinates = self::readList($wkt, $at, $depth, $type === 'MultiPoint');

        return match ($type) {
            'Point' => self::point(...[...$coordinates, $srid]),
            'LineString' => self::lineString($coordinates, $srid),
            'MultiPoint' => self::multiPoint($coordinates, $srid),
            'Polygon' => self::polygon($coordinates, $srid),
            'MultiLineString' => self::multiLineString($coordinates, $srid),
            default => self::multiPolygon($coordinates, $srid),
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

    /** @return array{float, float} */
    private static function readPoint(string $wkt, int &$at, ?string $close): array
    {
        if (preg_match('/\G\s*([-+]?[0-9.]+(?:[eE][-+]?\d+)?)\s+([-+]?[0-9.]+(?:[eE][-+]?\d+)?)/', $wkt, $m, 0, $at) !== 1) {
            throw new InvalidArgumentException(sprintf('Not WKT, a point of two numbers expected at %d: %s', $at, $wkt));
        }

        $at += strlen($m[0]);

        if ($close !== null) {
            self::expect($wkt, $at, $close);
        }

        return [(float) $m[1], (float) $m[2]];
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

        // EWKB: a flag for an SRID after the type; Z and M are not ours
        if (($code & 0x20000000) !== 0) {
            $srid = $uint();
        }

        if (($code & 0xC0000000) !== 0 || ($code & 0xFFFF) > 1000) {
            throw new InvalidArgumentException('A figure with Z or M: only x and y are read (docs/geometry.md).');
        }

        $srid ??= 0;
        $type = self::TYPES[$code & 0xFF] ?? throw new InvalidArgumentException(sprintf('No figure of WKB type %d.', $code & 0xFF));
        $point = static fn (): array => [$double(), $double()];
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
            return is_nan($p[0]) ? new self($type, [], $srid) : new self($type, $p, $srid);
        }

        if (in_array($type, ['LineString', 'Polygon'], true)) {
            return new self($type, $type === 'LineString' ? $line() : $rings(), $srid);
        }

        $parts = [];

        for ($n = $uint(); $n > 0; $n--) {
            $parts[] = self::readWkb($bytes, $at, $srid);
        }

        return $type === 'GeometryCollection'
            ? new self($type, [], $srid, $parts)
            : new self($type, array_map(static fn (self $p): array => $p->coordinates, $parts), $srid);
    }

    private function writeWkb(): string
    {
        $code = (int) array_search($this->type, self::TYPES, true);
        $head = pack('CV', 1, $code);
        $point = static fn (array $p): string => pack('ee', $p[0], $p[1]);
        $line = static fn (array $l): string => pack('V', count($l)) . implode('', array_map($point, $l));
        $rings = static fn (array $r): string => pack('V', count($r)) . implode('', array_map($line, $r));

        return $head . match ($this->type) {
            'Point' => $this->coordinates === [] ? pack('ee', NAN, NAN) : $point($this->coordinates),
            'LineString' => $line($this->coordinates),
            'Polygon' => $rings($this->coordinates),
            'GeometryCollection' => pack('V', count($this->parts)) . implode('', array_map(static fn (self $p): string => $p->writeWkb(), $this->parts)),
            default => pack('V', count($this->coordinates)) . implode('', array_map(
                fn (array $c): string => (new self((string) substr($this->type, 5), array_values($c), $this->srid))->writeWkb(),
                $this->coordinates,
            )),
        };
    }
}
