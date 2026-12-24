<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Box;
use EugeneErg\Preparer\Circle;
use Tests\Connection;
use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Enum\Dimension;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Geometry;
use EugeneErg\Preparer\Line;
use EugeneErg\Preparer\Path;
use EugeneErg\Preparer\Point;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Segment;
use EugeneErg\Preparer\SolidPolygon;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Type\BoxType;
use EugeneErg\Preparer\Type\GeometryType;
use EugeneErg\Preparer\Type\PathType;
use EugeneErg\Preparer\Type\PlaneFigureType;
use EugeneErg\Preparer\Type\PointType;
use EugeneErg\Preparer\Type\SegmentType;
use EugeneErg\Preparer\Type\SolidPolygonType;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** Figures (docs/geometry.md): PostGIS geometry and MySQL's own, the same values both ways. */
abstract class GeometryResultsTestCase extends TestCase
{
    private ?Connection $db = null;

    private ?PDO $pdo = null;

    private string $driver = '';

    abstract protected static function connect(): ?PDO;

    abstract protected static function prepare(PDO $pdo): void;

    protected function setUp(): void
    {
        $pdo = static::connect();

        if ($pdo === null) {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        static::prepare($pdo);
        $this->driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $this->pdo = $pdo;
        $this->db = new Connection($pdo);
    }

    private function db(): Connection
    {
        return $this->db ?? throw new \LogicException('No connection.');
    }

    private function places(): Table
    {
        $t = new Table('g_places', columns: [
            'id' => Column::integer()->primaryKey(),
            'at' => Column::geometry('Point', 4326),
            'shape' => Column::geometry()->nullable(),
        ]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $this->db()->execute(new CreateIndex('g_places_at', $t, [$t->at], spatial: true));

        return $t;
    }

    #[TestDox('figures go in and come back the same: every kind, x before y on the Earth too, SRID kept; = is the same figure')]
    public function testValues(): void
    {
        $t = $this->places();
        $shapes = [
            1 => Geometry::of('POLYGON((0 0, 4 0, 4 4, 0 4, 0 0), (1 1, 2 1, 2 2, 1 1))'),
            2 => Geometry::of('SRID=3857;LINESTRING(0 0, 1.5 2.25, -3 1e-7)'),
            3 => Geometry::of('MULTIPOINT(1 2, 3 4)'),
            4 => Geometry::of('MULTILINESTRING((0 0, 1 1), (2 2, 3 3))'),
            5 => Geometry::of('MULTIPOLYGON(((0 0, 1 0, 1 1, 0 0)), ((5 5, 6 5, 6 6, 5 5)))'),
            6 => Geometry::of('GEOMETRYCOLLECTION(POINT(1 2), LINESTRING(0 0, 1 1))'),
            7 => null,
        ];
        $rows = [];

        foreach ($shapes as $id => $shape) {
            $rows[] = ['id' => $id, 'at' => Geometry::point(37.6 + $id, 55.75, 4326), 'shape' => $shape];
        }

        $this->db()->execute(new InsertQuery($t, new Values(...$rows)));
        $read = $this->db()->fetchAll(new SelectQuery(['id' => $t->id, 'at' => $t->at, 'shape' => $t->shape], (new Rows())->from($t)->orderBy($t->id)));

        foreach ($read as $row) {
            $id = (int) $row['id'];
            self::assertEquals(Geometry::point(37.6 + $id, 55.75, 4326), $row['at'], "at $id");
            self::assertEquals($shapes[$id], $row['shape'], "shape $id");
        }

        self::assertSame('SRID=4326;POINT(38.6 55.75)', (string) $read[0]['at']);
        self::assertSame([2], array_map(
            static fn (array $r): int => (int) $r['id'],
            $this->db()->fetchAll(new SelectQuery(['id' => $t->id], (new Rows())->from($t)->where($t->at->equals('SRID=4326;POINT(39.6 55.75)')))),
        ));
        self::assertSame([], $this->db()->fetchAll(new SelectQuery(['id' => $t->id], (new Rows())->from($t)->where($t->at->equals('POINT(39.6 55.75)')))), 'another SRID');

        $this->expectException(PlacementException::class);
        $this->db()->fetchAll(new SelectQuery(['id' => $t->id], (new Rows())->from($t)->orderBy($t->shape)));
    }

    #[TestDox('functions: on a plane the same in both; on the Earth metres, edges along the Earth, x the longitude; the sphere the same to a millimetre')]
    public function testFunctions(): void
    {
        $t = $this->places();
        $this->db()->execute(new InsertQuery($t, new Values(
            ['id' => 1, 'at' => Geometry::point(37.6, 55.75, 4326), 'shape' => Geometry::of('POLYGON((0 0, 4 0, 4 3, 0 3, 0 0))')],
            ['id' => 2, 'at' => Geometry::point(30.3, 59.94, 4326), 'shape' => Geometry::of('LINESTRING(0 0, 3 4)')],
        )));
        $spb = Geometry::point(30.3, 59.94, 4326);
        $shape = \EugeneErg\Preparer\Type\GeometryType::of($t->shape->expression);
        $at = \EugeneErg\Preparer\Type\GeometryType::of($t->at->expression);
        self::assertInstanceOf(\EugeneErg\Preparer\Type\GeometryType::class, $shape);
        self::assertInstanceOf(\EugeneErg\Preparer\Type\GeometryType::class, $at);
        $box = 'SRID=4326;POLYGON((0 0, 90 0, 90 60, 0 60, 0 0))';
        $row = $this->db()->fetchOne(new SelectQuery([
            'plane_distance' => $shape->distance('POINT(7 7)'),
            'area' => $shape->area(),
            'length' => $shape->length(),
            'inside' => $shape->contains('POINT(1 1)'),
            'edge' => $shape->contains('POINT(4 1)'),
            'meets' => $shape->intersects('LINESTRING(4 1, 9 9)'),
            'within' => \EugeneErg\Preparer\Type\GeometryType::value('POINT(1 1)')->within($shape),
            'metres' => $at->distance($spb),
            'sphere' => $at->sphereDistance($spb),
            'x' => $at->x(),
            'y' => $at->y(),
            'srid' => $at->srid(),
            'north' => \EugeneErg\Preparer\Type\GeometryType::value($box)->contains('SRID=4326;POINT(45 61)'),
            'border' => \EugeneErg\Preparer\Type\GeometryType::value($box)->contains('SRID=4326;POINT(90 30)'),
            'earth_area' => \EugeneErg\Preparer\Type\GeometryType::value($box)->area(),
            'earth_length' => \EugeneErg\Preparer\Type\GeometryType::value('SRID=4326;LINESTRING(37.6 55.75, 30.3 59.94)')->length(),
        ], (new Rows())->from($t)->where($t->id->equals(1))));

        self::assertNotNull($row);
        self::assertEqualsWithDelta(5.0, (float) $row['plane_distance'], 1e-9);
        self::assertEqualsWithDelta(12.0, (float) $row['area'], 1e-9);
        self::assertEqualsWithDelta(0.0, (float) $row['length'], 1e-9);
        self::assertSame([true, false, true, true], array_map(static fn (mixed $v): bool => (bool) $v, [$row['inside'], $row['edge'], $row['meets'], $row['within']]));
        // the ellipsoid: PostGIS 636 254.79, MySQL 636 255.16 — formulas differ by 37 cm here
        self::assertEqualsWithDelta(636255.0, (float) $row['metres'], 1.0);
        self::assertEqualsWithDelta(634669.986, (float) $row['sphere'], 0.001);
        self::assertSame([37.6, 55.75, 4326], [(float) $row['x'], (float) $row['y'], (int) $row['srid']]);
        self::assertSame([true, false], [(bool) $row['north'], (bool) $row['border']], 'an edge along the Earth bulges north; the boundary is no inside');
        self::assertEqualsWithDelta(57897795e6, (float) $row['earth_area'], 2e7);
        self::assertEqualsWithDelta(636255.0, (float) $row['earth_length'], 1.0);

        $this->expectException(\InvalidArgumentException::class);
        $at->distance('POINT(1 1)');
    }

    #[TestDox('withinDistance(): the same points in both, by the spatial index; ST_DWithin in the string')]
    public function testWithinDistance(): void
    {
        $t = $this->places();
        $rows = [];

        for ($n = 0; $n < 400; $n++) {
            $rows[] = ['id' => $n + 1, 'at' => Geometry::point(36 + ($n % 20) * 0.1, 55 + intdiv($n, 20) * 0.1, 4326), 'shape' => null];
        }

        $this->db()->execute(new InsertQuery($t, new Values(...$rows)));
        $at = \EugeneErg\Preparer\Type\GeometryType::of($t->at->expression);
        self::assertInstanceOf(\EugeneErg\Preparer\Type\GeometryType::class, $at);
        $center = Geometry::point(37.0, 55.95, 4326);
        $near = new SelectQuery(['id' => $t->id], (new Rows())->from($t)->where($at->withinDistance($center, 20000))->orderBy($t->id));
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $this->db()->fetchAll($near));
        $exact = array_map(static fn (array $r): int => (int) $r['id'], $this->db()->fetchAll(
            new SelectQuery(['id' => $t->id], (new Rows())->from($t)->where($at->distance($center)->lessOrEquals(20000))->orderBy($t->id)),
        ));

        self::assertSame($exact, $ids);
        self::assertSame(20, count($ids));
        self::assertSame($ids, array_map(static fn (array $r): int => (int) $r['id'], $this->db()->fetchAll(
            \EugeneErg\Preparer\Sql::select("SELECT id FROM {$t} WHERE ST_DWithin(at, ST_GeomFromText('POINT(37 55.95)', 4326), 20000) ORDER BY id"),
        )));
    }

    #[TestDox('a point of a plane is PostgreSQL\'s own point: exact =, groups, functions, the index — and no PostGIS')]
    public function testPlanePoint(): void
    {
        if ($this->driver === 'pgsql') {
            // PostGIS out of sight: nothing below may need it
            ($this->pdo ?? throw new \LogicException('No connection.'))->exec('SET search_path TO preparer_geometry');
        }

        $t = new Table('g_points', columns: ['id' => Column::integer()->primaryKey(), 'at' => Column::point(), 'was' => Column::point()->nullable()]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $this->db()->execute(new CreateIndex('g_points_at', $t, [$t->at], spatial: true));
        $this->db()->execute(new InsertQuery($t, new Values(
            ['id' => 1, 'at' => Point::of(1, 2), 'was' => null],
            ['id' => 2, 'at' => Point::of(1.0000001, 2), 'was' => Point::of(0.1 + 0.2, -1e-7)],
            ['id' => 3, 'at' => Point::of(4, 6), 'was' => Point::of(4, 6)],
            ['id' => 4, 'at' => Point::of(1, 2), 'was' => null],
        )));
        $at = PointType::of($t->at->expression);
        $was = PointType::of($t->was->expression);
        self::assertInstanceOf(PointType::class, $at);
        self::assertInstanceOf(PointType::class, $was);
        $ids = fn (\EugeneErg\Preparer\Type\BooleanType $where): array => array_map(
            static fn (array $r): int => (int) $r['id'],
            $this->db()->fetchAll(new SelectQuery(['id' => $t->id], (new Rows())->from($t)->where($where)->orderBy($t->id))),
        );

        $rows = $this->db()->fetchAll(new SelectQuery(['at' => $t->at, 'was' => $t->was], (new Rows())->from($t)->orderBy($t->id)));
        self::assertEquals([Point::of(1.0000001, 2), Point::of(0.1 + 0.2, -1e-7)], array_values($rows[1]), 'every digit');
        self::assertNull($rows[0]['was']);

        self::assertSame([1, 4], $ids($at->equals(Point::of(1, 2))), 'no tolerance, as PostgreSQL\'s own ~= has');
        self::assertSame([2, 3], $ids($at->notEquals(Point::of(1, 2))));
        self::assertSame([3], $ids($at->equals($was)));
        self::assertSame([1, 3, 4], $ids($at->in(Point::of(1, 2), Point::of(4, 6))));
        self::assertSame([1, 4], $ids($at->contains('POINT(1 2)')));
        self::assertSame([1, 2, 4], $ids($at->withinDistance('POINT(1 2)', 4.9)));
        self::assertSame([1, 2, 3, 4], $ids($at->withinDistance('POINT(1 2)', 5)));
        self::assertSame([1, 4], $ids($at->withinDistance('POINT(1 2)', 0)), 'exact, not by the circle\'s tolerance');
        self::assertCount(3, $this->db()->fetchAll(new SelectQuery(['at' => $t->at], (new Rows())->from($t)->groupBy($t->at))));

        $row = $this->db()->fetchOne(new SelectQuery([
            'd' => $at->distance('POINT(4 6)'), 'x' => $at->x(), 'y' => $at->y(), 'none' => $was->x(), 'far' => $was->distance($at),
        ], (new Rows())->from($t)->where($t->id->equals(1))));
        self::assertNotNull($row);
        self::assertSame([5.0, 1.0, 2.0, null, null], [(float) $row['d'], (float) $row['x'], (float) $row['y'], $row['none'], $row['far']]);

        $this->db()->execute(Sql::statement("UPDATE {$t} SET was = at WHERE at = ST_GeomFromText('POINT(1 2)')"));
        self::assertSame([1, 3, 4], $ids($at->equals($was)));

        $read = $this->db()->schema()->table('g_points');
        self::assertNotNull($read);
        self::assertSame($this->db()->compile(new CreateTable($t))->sql, $this->db()->compile(new CreateTable($read))->sql);
        $index = $this->db()->schema()->indexes('g_points')[0] ?? null;
        self::assertInstanceOf(CreateIndex::class, $index);
        self::assertTrue($index->spatial);
    }

    #[TestDox('a point of a plane with figures of the standard: compared, measured and written as figures; another SRID or shape is refused')]
    public function testPlanePointAmongFigures(): void
    {
        $t = new Table('g_mixed', columns: ['id' => Column::integer()->primaryKey(), 'at' => Column::point()->nullable(), 'shape' => Column::geometry()->nullable()]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $this->db()->execute(new InsertQuery($t, new Values(
            ['id' => 1, 'at' => Geometry::point(1, 1), 'shape' => Geometry::of('POLYGON((0 0, 4 0, 4 4, 0 4, 0 0))')],
            ['id' => 2, 'at' => Geometry::point(4, 1), 'shape' => Geometry::of('POLYGON((0 0, 4 0, 4 4, 0 4, 0 0))')],
            ['id' => 3, 'at' => Geometry::point(7, 8), 'shape' => Geometry::point(7, 8)],
            ['id' => 4, 'at' => null, 'shape' => Geometry::point(5, 5, 3857)],
        )));
        $at = PointType::of($t->at->expression);
        $shape = GeometryType::of($t->shape->expression);
        self::assertInstanceOf(PointType::class, $at);
        self::assertInstanceOf(GeometryType::class, $shape);
        $rows = $this->db()->fetchAll(new SelectQuery([
            'in' => $shape->contains($at), 'same' => $at->figure()->equals($shape), 'far' => $at->distance($shape),
        ], (new Rows())->from($t)->where($t->id->lessOrEquals(3))->orderBy($t->id)));
        self::assertSame(
            [[true, false, 0.0], [false, false, 0.0], [true, true, 0.0]],
            array_map(static fn (array $r): array => [(bool) $r['in'], (bool) $r['same'], (float) $r['far']], $rows),
        );

        // a point into a column of any figure, and such a figure into a column of points
        $this->db()->execute(Sql::statement("UPDATE {$t} SET shape = at WHERE id = 1"));
        $this->db()->execute(Sql::statement("UPDATE {$t} SET at = CAST(shape AS point) WHERE id = 3"));
        self::assertEquals(
            [Geometry::point(1, 1), Geometry::point(7, 8)],
            array_column($this->db()->fetchAll(new SelectQuery(['shape' => $t->shape], (new Rows())->from($t)->where($t->id->in(1, 3))->orderBy($t->id))), 'shape'),
        );

        try {
            $this->db()->execute((new \EugeneErg\Preparer\Query\UpdateQuery($t))->set(['at' => $t->shape]));
            self::fail('a figure into a point, unsaid');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('->to(Column::point())', $e->getMessage());
        }

        foreach (['UPDATE %s SET at = CAST(shape AS point) WHERE id = 2', 'UPDATE %s SET at = CAST(shape AS point) WHERE id = 4'] as $i => $sql) {
            try {
                $i === 0
                    ? $this->db()->execute(Sql::statement("UPDATE {$t} SET at = CAST(shape AS point) WHERE id = 2"))
                    : $this->db()->execute(Sql::statement("UPDATE {$t} SET at = CAST(shape AS point) WHERE id = 4"));
                self::fail($sql);
            } catch (\PDOException | \EugeneErg\Preparer\Exception\QueryException) {
                self::addToAssertionCount(1);
            }
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->db()->execute(new InsertQuery($t, new Values(['id' => 9, 'at' => Geometry::point(1, 1, 4326), 'shape' => null])));
    }

    #[TestDox('area() and length() of every kind of figure: 0 where it has none, NULL of NULL; a collection fails in MySQL, which does not add it up')]
    public function testMeasures(): void
    {
        $t = $this->places();
        $figures = [
            'POINT(1 1)' => [0.0, 0.0], 'MULTIPOINT(1 1, 2 2)' => [0.0, 0.0], 'LINESTRING(0 0, 3 4)' => [0.0, 5.0], 'MULTILINESTRING((0 0, 3 4))' => [0.0, 5.0],
            'POLYGON((0 0, 4 0, 4 3, 0 0))' => [6.0, 0.0], 'MULTIPOLYGON(((0 0, 4 0, 4 3, 0 0)))' => [6.0, 0.0],
        ];
        $rows = [['id' => 100, 'at' => Geometry::point(1, 1, 4326), 'shape' => null]];

        foreach (array_keys($figures) as $i => $wkt) {
            $rows[] = ['id' => $i + 1, 'at' => Geometry::point(1, 1, 4326), 'shape' => Geometry::of($wkt)];
        }

        $this->db()->execute(new InsertQuery($t, new Values(...$rows)));
        $shape = GeometryType::of($t->shape->expression);
        self::assertInstanceOf(GeometryType::class, $shape);
        $read = $this->db()->fetchAll(new SelectQuery(['area' => $shape->area(), 'length' => $shape->length()], (new Rows())->from($t)->orderBy($t->id)));

        self::assertSame(
            [...array_values($figures), [null, null]],
            array_map(static fn (array $r): array => array_map(static fn (mixed $v): ?float => $v === null ? null : (float) $v, [$r['area'], $r['length']]), $read),
        );

        if ($this->driver === 'mysql') {
            $this->db()->execute(new InsertQuery($t, new Values(['id' => 200, 'at' => Geometry::point(1, 1, 4326), 'shape' => Geometry::of('GEOMETRYCOLLECTION(LINESTRING(0 0, 3 4))')])));
            $this->expectException(\EugeneErg\Preparer\Exception\QueryException::class);
            $this->expectExceptionMessage('no length of a GEOMETRYCOLLECTION');
            $this->db()->fetchAll(new SelectQuery(['length' => $shape->length()], (new Rows())->from($t)));
        }
    }

    #[TestDox('a solid polygon: one outline without holes, its vertices as given; = without PostGIS; measured and met as a polygon of the standard; read back')]
    public function testSolidPolygon(): void
    {
        $t = new Table('g_zones', columns: ['id' => Column::integer()->primaryKey(), 'zone' => Column::solidPolygon(), 'at' => Column::point()->nullable(), 'shape' => Column::geometry()->nullable()]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $this->db()->execute(new CreateIndex('g_zones_zone', $t, [$t->zone], spatial: true));
        $square = SolidPolygon::of([[0, 0], [4, 0], [4, 4], [0, 4]]);
        $fine = SolidPolygon::of([[0.1 + 0.2, -1e-7], [1e9 / 7, 0], [1, 2 / 3]]);
        $this->db()->execute(new InsertQuery($t, new Values(
            ['id' => 1, 'zone' => $square, 'at' => Geometry::point(1, 1), 'shape' => null],
            ['id' => 2, 'zone' => $fine, 'at' => null, 'shape' => $square],
            // a polygon of the standard without holes is one too
            ['id' => 3, 'zone' => Geometry::of('POLYGON((4 0, 4 4, 0 4, 0 0, 4 0))'), 'at' => Geometry::point(4, 1), 'shape' => null],
        )));
        $zone = SolidPolygonType::of($t->zone->expression);
        $at = PointType::of($t->at->expression);
        self::assertInstanceOf(SolidPolygonType::class, $zone);
        self::assertInstanceOf(PointType::class, $at);
        $ids = fn (\EugeneErg\Preparer\Type\BooleanType $where): array => array_map(
            static fn (array $r): int => (int) $r['id'],
            $this->db()->fetchAll(new SelectQuery(['id' => $t->id], (new Rows())->from($t)->where($where)->orderBy($t->id))),
        );

        $rows = $this->db()->fetchAll(new SelectQuery(['zone' => $t->zone, 'shape' => $t->shape], (new Rows())->from($t)->orderBy($t->id)));
        self::assertEquals([$square, $fine, SolidPolygon::of([[4, 0], [4, 4], [0, 4], [0, 0]])], array_column($rows, 'zone'));
        self::assertEquals($square->geometry(), $rows[1]['shape'], 'into a column of any figure — as the polygon it is');

        self::assertSame([1], $ids($zone->equals($square)), 'the same vertices in the same order');
        self::assertSame([1], $ids($zone->contains($at)), 'the outline is not inside');
        self::assertSame([1], $ids($at->within($zone)));
        self::assertSame([1, 3], $ids($zone->intersects($at)));
        self::assertSame([1, 2, 3], $ids($zone->withinDistance('POINT(5 1)', 1)));
        self::assertSame([1, 3], $ids($zone->area()->equals(16)));
        self::assertSame([1], array_map(static fn (array $r): int => (int) $r['id'], $this->db()->fetchAll(
            Sql::select("SELECT id FROM {$t} WHERE ST_Contains(zone, at) AND ST_Area(zone) = 16"),
        )));

        $read = $this->db()->schema()->table('g_zones');
        self::assertNotNull($read);
        self::assertSame($this->db()->compile(new CreateTable($t))->sql, $this->db()->compile(new CreateTable($read))->sql);
        $index = $this->db()->schema()->indexes('g_zones')[0] ?? null;
        self::assertInstanceOf(CreateIndex::class, $index);
        self::assertSame($this->db()->compile(new CreateIndex('g_zones_zone', $t, [$t->zone], spatial: true))->sql, $this->db()->compile($index)->sql);

        foreach ([Geometry::of('POLYGON((0 0, 9 0, 9 9, 0 0), (5 1, 6 1, 6 2, 5 1))'), Geometry::point(1, 1)] as $other) {
            try {
                $this->db()->execute(new InsertQuery($t, new Values(['id' => 9, 'zone' => $other, 'at' => null, 'shape' => null])));
                self::fail((string) $other);
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        // a figure of the database may have holes
        $this->expectException(\InvalidArgumentException::class);
        $this->db()->execute(Sql::statement("UPDATE {$t} SET zone = shape"));
    }

    #[TestDox('paths and segments: open and closed told apart, every digit kept; length with the closing part; as lines of the standard among others; read back with their indexes')]
    public function testPathsAndSegments(): void
    {
        $t = new Table('g_lines', columns: ['id' => Column::integer()->primaryKey(), 'way' => Column::path(), 'part' => Column::segment(), 'shape' => Column::geometry()->nullable()]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $this->db()->execute(new CreateIndex('g_lines_way', $t, [$t->way], spatial: true));
        $this->db()->execute(new CreateIndex('g_lines_part', $t, [$t->part], spatial: true));
        $corner = [[0, 0], [4, 0], [4, 3]];
        // 0.1 + 0.2 and the like: what JSON of MySQL would round
        $fine = [[0.1 + 0.2, -9.80908925027372e-7], [1e9 / 7, 123456789.12345679], [1, 2 / 3]];
        $ways = [Path::open($corner), Path::closed($corner), Path::open([...$corner, [0, 0]]), Path::closed($fine), Path::closed([[0, 0], [5, 0]])];
        $parts = [Segment::of([0, 0], [3, 4]), Segment::of([3, 4], [0, 0]), Segment::of($fine[0], $fine[1]), Segment::of([1, 1], [1, 1]), Segment::of([9, 9], [9, 10])];
        $rows = [];

        foreach ($ways as $i => $way) {
            $rows[] = ['id' => $i + 1, 'way' => $way, 'part' => $parts[$i], 'shape' => $i % 2 === 0 ? $way : $parts[$i]];
        }

        $this->db()->execute(new InsertQuery($t, new Values(...$rows)));
        $way = PathType::of($t->way->expression);
        $part = SegmentType::of($t->part->expression);
        self::assertInstanceOf(PathType::class, $way);
        self::assertInstanceOf(SegmentType::class, $part);
        $ids = fn (\EugeneErg\Preparer\Type\BooleanType $where): array => array_map(
            static fn (array $r): int => (int) $r['id'],
            $this->db()->fetchAll(new SelectQuery(['id' => $t->id], (new Rows())->from($t)->where($where)->orderBy($t->id))),
        );

        $read = $this->db()->fetchAll(new SelectQuery(['way' => $t->way, 'part' => $t->part, 'figure' => $way->figure(), 'closed' => $way->isClosed(), 'length' => $way->length()], (new Rows())->from($t)->orderBy($t->id)));
        self::assertEquals($ways, array_column($read, 'way'));
        self::assertEquals($parts, array_column($read, 'part'));
        self::assertEquals(array_map(static fn (Path $p): Geometry => $p->geometry(), $ways), array_column($read, 'figure'));
        self::assertSame([false, true, false, true, true], array_map(boolval(...), array_column($read, 'closed')));
        self::assertSame([7.0, 12.0, 12.0], array_map(floatval(...), array_slice(array_column($read, 'length'), 0, 3)));
        self::assertSame(10.0, (float) (is_numeric($read[4]['length']) ? $read[4]['length'] : -1));

        self::assertSame([1], $ids($way->equals($ways[0])), 'by its points, not their number as PostgreSQL\'s path = path');
        self::assertSame([2], $ids($way->equals($ways[1])));
        self::assertSame([1, 2], $ids($way->in($ways[0], $ways[1])));
        self::assertSame([3], $ids($way->same($ways[2])));
        self::assertSame([1], $ids($part->equals($parts[0])), 'from and to in their order');
        self::assertSame([2, 3], $ids($way->withinDistance('POINT(2 1.5)', 0)), 'only the closed way comes back through it');
        self::assertSame([5], $ids($part->withinDistance(Geometry::point(9, 11), 1)));
        self::assertSame([1, 2, 3, 5], $ids($way->intersects($parts[0])));
        self::assertSame([1], array_map(static fn (array $r): int => (int) $r['id'], $this->db()->fetchAll(
            Sql::select("SELECT id FROM {$t} WHERE ST_Length(part) = 5 AND ST_Length(way) = 7"),
        )));

        $table = $this->db()->schema()->table('g_lines');
        self::assertNotNull($table);
        self::assertSame($this->db()->compile(new CreateTable($t))->sql, $this->db()->compile(new CreateTable($table))->sql);
        $indexes = array_map(fn (\EugeneErg\Preparer\Ddl\DdlStatement $i): string => $this->db()->compile($i)->sql, $this->db()->schema()->indexes('g_lines'));
        sort($indexes);
        self::assertSame([
            $this->db()->compile(new CreateIndex('g_lines_part', $t, [$t->part], spatial: true))->sql,
            $this->db()->compile(new CreateIndex('g_lines_way', $t, [$t->way], spatial: true))->sql,
        ], $indexes);

        $this->expectException(\InvalidArgumentException::class);
        $this->db()->execute(new InsertQuery($t, new Values(['id' => 9, 'way' => $ways[0], 'part' => Geometry::of('LINESTRING(0 0, 1 1, 2 2)'), 'shape' => null])));
    }

    #[TestDox('boxes: any two opposite corners, every digit; = by the corners, not by the area as PostgreSQL\'s; as rectangles of the standard among others; read back')]
    public function testBoxes(): void
    {
        $t = new Table('g_boxes', columns: ['id' => Column::integer()->primaryKey(), 'area' => Column::box(), 'shape' => Column::geometry()->nullable()]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $this->db()->execute(new CreateIndex('g_boxes_area', $t, [$t->area], spatial: true));
        $boxes = [Box::of([0, 0], [1, 4]), Box::of([2, 0], [0, 2]), Box::of([0.1 + 0.2, -9.80908925027372e-7], [-1e9 / 7, 2 / 3])];
        $this->db()->execute(new InsertQuery($t, new Values(
            ['id' => 1, 'area' => $boxes[0], 'shape' => $boxes[1]],
            ['id' => 2, 'area' => $boxes[1], 'shape' => null],
            ['id' => 3, 'area' => $boxes[2], 'shape' => null],
            // a rectangle of the standard, from another corner and the other way around
            ['id' => 4, 'area' => Geometry::of('POLYGON((9 9, 9 5, 5 5, 5 9, 9 9))'), 'shape' => null],
        )));
        $area = BoxType::of($t->area->expression);
        self::assertInstanceOf(BoxType::class, $area);
        $ids = fn (\EugeneErg\Preparer\Type\BooleanType $where): array => array_map(
            static fn (array $r): int => (int) $r['id'],
            $this->db()->fetchAll(new SelectQuery(['id' => $t->id], (new Rows())->from($t)->where($where)->orderBy($t->id))),
        );

        $read = $this->db()->fetchAll(new SelectQuery(['area' => $t->area, 'figure' => $area->figure(), 'shape' => $t->shape], (new Rows())->from($t)->orderBy($t->id)));
        self::assertEquals([...$boxes, Box::of([5, 5], [9, 9])], array_column($read, 'area'));
        self::assertEquals(array_map(static fn (Box $b): Geometry => $b->geometry(), [...$boxes, Box::of([5, 5], [9, 9])]), array_column($read, 'figure'));
        self::assertEquals($boxes[1]->geometry(), $read[0]['shape']);

        self::assertSame([1], $ids($area->equals($boxes[0])), 'the second has the same area');
        self::assertSame([1, 2], $ids($area->area()->equals(4)));
        self::assertSame([1, 2], $ids($area->in($boxes[0], $boxes[1])));
        self::assertSame([2], $ids($area->contains('POINT(1 1)')), 'on the edge of the first');
        self::assertSame([1, 2], $ids($area->withinDistance('POINT(2 2)', 2)), 'the third is 2.16 away');

        $table = $this->db()->schema()->table('g_boxes');
        self::assertNotNull($table);
        self::assertSame($this->db()->compile(new CreateTable($t))->sql, $this->db()->compile(new CreateTable($table))->sql);
        $index = $this->db()->schema()->indexes('g_boxes')[0] ?? null;
        self::assertInstanceOf(CreateIndex::class, $index);
        self::assertSame($this->db()->compile(new CreateIndex('g_boxes_area', $t, [$t->area], spatial: true))->sql, $this->db()->compile($index)->sql);

        $this->expectException(\InvalidArgumentException::class);
        $this->db()->execute(new InsertQuery($t, new Values(['id' => 9, 'area' => Geometry::of('POLYGON((0 0, 2 1, 1 3, -1 2, 0 0))'), 'shape' => null])));
    }

    #[TestDox('nothing is lost silently: a point with a height into a point of a plane is refused; a column in SRID 0 holds only that, read back so')]
    public function testNothingLost(): void
    {
        $t = new Table('g_strict', columns: ['id' => Column::integer()->primaryKey(), 'at' => Column::point()->nullable(), 'zero' => Column::geometry('Polygon', 0)->nullable(), 'shape' => Column::geometry()->nullable()]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $read = $this->db()->schema()->table('g_strict');
        self::assertNotNull($read);
        self::assertSame($this->db()->compile(new CreateTable($t))->sql, $this->db()->compile(new CreateTable($read))->sql);

        $pdo = $this->pdo ?? throw new \LogicException('No connection.');

        if ($this->driver === 'pgsql') {
            $pdo->exec("INSERT INTO g_strict (id, shape) VALUES (1, ST_GeomFromText('POINT Z (1 2 3)'))");

            try {
                $this->db()->execute(Sql::statement("UPDATE {$t} SET at = CAST(shape AS point)"));
                self::fail('the height is lost');
            } catch (\EugeneErg\Preparer\Exception\QueryException $e) {
                self::assertStringContainsString('not a point of a plane', $e->getMessage());
            }
        }

        $this->expectException(\EugeneErg\Preparer\Exception\QueryException::class);
        $this->db()->execute(new InsertQuery($t, new Values(['id' => 2, 'at' => null, 'zero' => Geometry::of('SRID=4326;POLYGON((0 0, 1 0, 1 1, 0 0))'), 'shape' => null])));
    }

    #[TestDox('a height and a measure: PostGIS keeps, reads and measures them; MySQL refuses before the database')]
    public function testDimensions(): void
    {
        $t = new Table('g_high', columns: [
            'id' => Column::integer()->primaryKey(),
            'peak' => Column::geometry('Point', 4326, Dimension::XYZ),
            'way' => Column::geometry('LineString', 0, Dimension::XYZM),
            'mark' => Column::geometry('Point', null, Dimension::XYM),
            'solid' => Column::geometry(null, null, Dimension::XYZ),
            'flat' => Column::geometry(null, null, Dimension::XY),
            'some' => Column::geometry('Point', 0, Dimension::Any),
            'shape' => Column::geometry(),
        ]);

        if ($this->driver === 'mysql') {
            $bare = new Table('g');
            $shape = $bare->column('shape', Column::geometry(null, null, Dimension::XYZ));

            foreach ([
                new CreateTable($t),
                new SelectQuery(['v' => GeometryType::value(Geometry::point(1, 2, z: 3))]),
                new SelectQuery(['v' => $shape->z()], (new Rows())->from($bare)),
            ] as $i => $query) {
                try {
                    $this->db()->compile($query);
                    self::fail('#' . $i);
                } catch (PlacementException $e) {
                    self::assertStringContainsString('no height nor measure', $e->getMessage(), '#' . $i);
                }
            }

            return;
        }

        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $read = $this->db()->schema()->table('g_high');
        self::assertNotNull($read);
        self::assertSame($this->db()->compile(new CreateTable($t))->sql, $this->db()->compile(new CreateTable($read))->sql);

        foreach (['peak', 'way', 'mark', 'solid', 'flat', 'some', 'shape'] as $name) {
            self::assertEquals($t->getColumns()[$name]->type, $read->getColumns()[$name]->type, $name);
        }

        $row = [
            'id' => 1, 'peak' => Geometry::point(86.925, 27.988, 4326, z: 8848.86), 'way' => Geometry::lineString([[0, 0, 0, 1], [0, 3, 4, 2]]),
            'mark' => Geometry::point(1, 2, m: 7), 'solid' => Geometry::of('GEOMETRYCOLLECTION Z (POINT Z (1 2 3))'), 'flat' => Geometry::point(1, 2),
            'some' => Geometry::point(1, 2, z: 5), 'shape' => Geometry::point(1, 2, z: 9),
        ];
        $this->db()->execute((new InsertQuery($t))->set($row));
        $this->db()->execute((new InsertQuery($t))->set(['id' => 2, 'some' => Geometry::point(1, 2), 'shape' => Geometry::point(4, 6)] + $row));
        self::assertEquals($row, $this->db()->fetchOne(new SelectQuery(array_map(static fn (string $n) => $t->{$n}, array_combine(array_keys($row), array_keys($row))), (new Rows())->from($t)->where($t->id->equals(1)))));

        $one = fn (\EugeneErg\Preparer\Type\AbstractType $v, int $id = 1): mixed => ($this->db()->fetchOne(new SelectQuery(['v' => $v], (new Rows())->from($t)->where($t->id->equals($id)))) ?? [])['v'] ?? null;
        $high = $t->column('shape', Column::geometry('Point', null, Dimension::XYZ));
        self::assertSame(8848.86, $one($t->peak->z()));
        self::assertSame(7.0, $one($t->mark->m()));
        self::assertSame(9.0, $one($high->z()));
        self::assertSame(['z' => 8848.86, 'm' => 7.0, 'd' => 9.0], $this->db()->fetchOne(Sql::select("SELECT ST_Z(peak) AS z, ST_M(mark) AS m, ST_3DDistance({$high}, ST_GeomFromText('POINT Z (1 2 0)')) AS d FROM {$t} WHERE id = 1")));
        self::assertSame(13.0, $one($high->distance3d(Geometry::point(4, 6, z: 21))));
        // everything else is by x and y, whatever the dimension: the length on the Earth too
        self::assertSame(5.0, $one($t->shape->distance(Geometry::point(4, 6, z: 21))));
        self::assertSame(3.0, $one($t->way->length()));
        self::assertEqualsWithDelta(0, $one(GeometryType::value('SRID=4326;LINESTRING Z (0 0 0, 0 0 100)')->length()), 1e-9);
        self::assertTrue($one($t->shape->withinDistance(Geometry::point(1, 3), 1)));
        // said to be of a dimension, the column stays itself where it does not matter: its index serves
        self::assertStringContainsString('ST_DWithin("t1"."shape",', $this->db()->compile(new SelectQuery(['v' => $high->withinDistance(Geometry::point(1, 3), 1)], (new Rows())->from($t)))->sql);
        self::assertTrue($one($t->peak->equals($row['peak'])));
        self::assertEquals($row['flat'], $one($t->flat->to(Column::point())->to(Column::geometry())));

        // a row of another dimension than said
        foreach ([$high->z(), $high->distance3d(Geometry::point(1, 2, z: 0)), $t->column('some', Column::geometry('Point', 0, Dimension::XYZ))->z(), $t->shape->to(Column::point())] as $i => $value) {
            try {
                $one($value, $i === 3 ? 1 : 2);
                self::fail('another dimension #' . $i);
            } catch (\EugeneErg\Preparer\Exception\QueryException $e) {
                self::assertMatchesRegularExpression('/not a (figure XYZ|point of a plane)/', $e->getMessage(), '#' . $i);
            }
        }

        // what a column does not hold, the database refuses from any hand
        foreach (["flat = 'POINT Z (1 2 3)'", "some = 'LINESTRING(0 0, 1 1)'", "some = 'SRID=4326;POINT(1 2)'", "peak = 'SRID=4326;POINT(1 2)'"] as $set) {
            try {
                ($this->pdo ?? throw new \LogicException('No connection.'))->exec("UPDATE g_high SET $set");
                self::fail($set);
            } catch (\PDOException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[TestDox('a height is asked for where it is known to be: otherwise an error before the database')]
    public function testDimensionErrors(): void
    {
        $t = new Table('g', columns: ['at' => Column::geometry('Point', 4326), 'peak' => Column::geometry('Point', 4326, Dimension::XYZ), 'shape' => Column::geometry(), 'p' => Column::geometry('Point', 0, Dimension::XYZ)]);

        foreach ([
            'has a height is not known' => static fn () => $t->shape->z(),
            'has a measure is not known' => static fn () => $t->shape->m(),
            'XY has not a height' => static fn () => $t->at->z(),
            'XYZ has not a measure' => static fn () => $t->peak->m(),
            'is described with another type' => static fn () => $t->column('at', Column::geometry('Point', 4326, Dimension::XYZ)),
            'XYZ is never the same as one XY' => static fn () => $t->peak->equals(Geometry::point(1, 2, 4326)),
            'XY is never the same as one XYZ' => static fn () => Sql::select("SELECT 1 AS a FROM {$t} WHERE at = ST_GeomFromText('POINT Z (1 2 3)', 4326)"),
            'no distance with a height' => static fn () => $t->peak->distance3d(Geometry::point(1, 2, 4326, z: 3)),
            'XY into a column of figures XYZ' => fn () => $this->db()->compile((new InsertQuery($t))->set(['peak' => Geometry::point(1, 2, 4326)])),
            'XYZ into a column of figures XY' => fn () => $this->db()->compile((new InsertQuery($t))->set(['at' => $t->peak])),
            'not POINT Z (1 2 3)' => fn () => $this->db()->compile((new InsertQuery(new Table('g', columns: ['x' => Column::point()])))->set(['x' => Geometry::point(1, 2, z: 3)])),
        ] as $message => $call) {
            try {
                $call();
                self::fail($message);
            } catch (\InvalidArgumentException | PlacementException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        self::assertEquals(Column::geometry('Point', 4326, Dimension::XYZ)->type, Sql::statement('CREATE TABLE v (a geometry(PointZ, 4326) NOT NULL)')->table->getColumns()['a']->type); // @phpstan-ignore property.notFound
    }

    #[TestDox('a circle and an endless line: the numbers exact, the same measures in both databases, the edge is not inside')]
    public function testCircleAndLine(): void
    {
        $t = new Table('g_round', columns: ['id' => Column::integer()->primaryKey(), 'c' => Column::circle(), 'l' => Column::line(), 'at' => Column::point(), 'shape' => Column::geometry()->nullable()]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $read = $this->db()->schema()->table('g_round');
        self::assertNotNull($read);
        self::assertSame($this->db()->compile(new CreateTable($t))->sql, $this->db()->compile(new CreateTable($read))->sql);

        $rows = [
            ['id' => 1, 'c' => Circle::of([0, 0], 5), 'l' => Line::of(3, 4, 5), 'at' => Point::of(3, 4), 'shape' => null],
            ['id' => 2, 'c' => Circle::of([0.1, 1 / 3], 2 / 3), 'l' => Line::of(0.1, 1 / 3, 2 / 3), 'at' => Point::of(6, 8), 'shape' => null],
            ['id' => 3, 'c' => Circle::of([3, 0], 3), 'l' => Line::of(1, 0, 1), 'at' => Point::of(0, 1), 'shape' => null], // both ends of its line are one point
            ['id' => 4, 'c' => Circle::of([1, 1], 0), 'l' => Line::of(0, 0.5, 1e20), 'at' => Point::of(1, 1), 'shape' => null],
        ];
        $this->db()->execute(new InsertQuery($t, new Values(...$rows)));
        self::assertEquals($rows, $this->db()->fetchAll(new SelectQuery(['id' => $t->id, 'c' => $t->c, 'l' => $t->l, 'at' => $t->at, 'shape' => $t->shape], (new Rows())->from($t)->orderBy($t->id))));

        $of = fn (\EugeneErg\Preparer\Type\AbstractType $v): array => array_map(static fn (array $r): mixed => $r['v'], $this->db()->fetchAll(new SelectQuery(['v' => $v], (new Rows())->from($t)->orderBy($t->id))));
        $near = static function (array $expected, array $actual, string $what): void {
            foreach ($expected as $i => $value) {
                self::assertEqualsWithDelta($value, $actual[$i], 1e-9, "$what #$i");
            }
        };
        $circle = Circle::of([0, 0], 5);

        self::assertEquals([Point::of(0, 0), Point::of(0.1, 1 / 3), Point::of(3, 0), Point::of(1, 1)], $of($t->c->center()));
        self::assertSame([5.0, 2 / 3, 3.0, 0.0], $of($t->c->radius()));
        $near([25 * M_PI, M_PI * 4 / 9, 9 * M_PI, 0], $of($t->c->area()), 'area');
        // (3, 4) is on the edge of the first circle: not inside
        self::assertSame([false, false, false, false], $of($t->c->contains(Point::of(3, 4))));
        self::assertSame([true, true, true, false], $of($t->c->contains(Point::of(0.1, 0.1))));
        self::assertSame([false, false, true, true], $of($t->at->within($circle)));
        self::assertSame([true, false, true, true], $of($t->at->intersects($circle)));
        $near([0, 5, 0, 0], $of($t->at->distance($circle)), 'point to circle');
        $near([0, 5, 0, 0], $of(PlaneFigureType::figureValue($circle)->distance($t->at)), 'circle to point');
        self::assertSame([true, false, true, true], $of($t->at->withinDistance($circle, 4.9)));
        self::assertSame([true, true, false, true], $of($t->c->within($circle)));
        self::assertSame([true, false, true, false], $of($t->c->contains(Circle::of([2, 0], 2))));
        self::assertSame([true, false, true, false], $of($t->c->intersects(Circle::of([7, 0], 2))));
        $near([5, sqrt(9.9 ** 2 + 1 / 9) - 2 / 3, 4, sqrt(82)], $of($t->c->distance(Circle::of([10, 0], 0))), 'circles');
        self::assertSame([true, false, false, false], $of($t->c->equals($circle)));
        self::assertSame([true, false, true, false], $of($t->c->in($circle, Circle::of([3, 0], 3))));

        $near([1, 2 / 3 / sqrt(0.01 + 1 / 9), 1, 2e20], $of($t->l->distance(Point::of(0, 0))), 'line');
        $near([6, 11, 1.8, 2.4], $of($t->at->distance(Line::of(3, 4, 5))), 'point to line');
        self::assertSame([true, false, true, false], $of($t->l->withinDistance(Point::of(0, 0), 1.5)));
        self::assertSame([true, false, false, false], $of($t->l->equals(Line::of(3, 4, 5))));
        self::assertSame([false, false, false, false], $of($t->l->equals(Line::of(6, 8, 10)))); // the same line, another value

        self::assertEquals(
            [['r' => 5.0, 'x' => 0.0, 'd' => 0.0, 'n' => 1.0, 'e' => false]],
            $this->db()->fetchAll(Sql::select("SELECT radius(c) AS r, ST_X(center(c)) AS x, ST_Distance(c, at) AS d, ST_Distance(l, ST_GeomFromText('POINT(0 0)')) AS n, ST_Contains(c, at) AS e
                FROM {$t} WHERE ST_DWithin(at, c, 1) AND ST_Area(c) > 70")),
        );

        foreach ([
            fn () => $t->c->contains(Geometry::of('POLYGON((0 0, 1 0, 1 1, 0 0))')), fn () => $t->c->contains($t->shape), fn () => $t->c->figure(), fn () => $t->l->contains(Point::of(1, 1)),
            fn () => $t->l->distance($t->c), fn () => $t->shape->contains($t->c), fn () => $t->c->equals($t->l), fn () => $this->db()->execute((new \EugeneErg\Preparer\Query\UpdateQuery($t))->set(['shape' => $t->c])),
            static fn () => Circle::of([0, 0], -1), static fn () => Line::of(0, 0, 1), static fn () => Line::of(1e-7, 0, 1), static fn () => Line::through([1, 1], [1, 1]),
        ] as $i => $call) {
            try {
                $call();
                self::fail('refused #' . $i);
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        $index = new CreateIndex('g_round_c', $t, [$t->c], spatial: true);

        if ($this->driver === 'mysql') {
            // what is no circle and no line is refused from any hand
            foreach (["c = ST_GeomFromText('LINESTRING(1 1, -2 0)')", "c = ST_GeomFromText('LINESTRING(1 1, 2 1)')", "l = ST_GeomFromText('LINESTRING(0 0, 2 0)')"] as $set) {
                try {
                    ($this->pdo ?? throw new \LogicException('No connection.'))->exec("UPDATE g_round SET $set");
                    self::fail($set);
                } catch (\PDOException) {
                    self::addToAssertionCount(1);
                }
            }

            $this->expectException(PlacementException::class);
            $this->db()->compile($index);

            return;
        }

        $this->db()->execute($index);
        $read = $this->db()->schema()->table('g_round');
        self::assertNotNull($read);
        $pdo = $this->pdo ?? throw new \LogicException('No connection.');
        $pdo->exec('SET enable_seqscan = off');

        foreach ([$t->c->contains(Point::of(1, 1)), $t->c->withinDistance(Point::of(1, 1), 3), $t->c->intersects($circle), $t->c->contains($circle)] as $i => $condition) {
            $query = $this->db()->compile(new SelectQuery(['id' => $t->id], (new Rows())->from($t)->where($condition)));
            $plan = $pdo->prepare('EXPLAIN ' . $query->sql);
            $plan->execute($query->params);
            self::assertStringContainsString('g_round_c', implode("\n", $plan->fetchAll(PDO::FETCH_COLUMN)), '#' . $i);
        }

        $pdo->exec('SET enable_seqscan = on');
        $pdo->exec("INSERT INTO g_round (id, c, l, at) VALUES (9, '<(NaN,1),Infinity>', '{1,NaN,0}', '(0,0)')");
        $odd = $this->db()->fetchOne(new SelectQuery(['c' => $t->c], (new Rows())->from($t)->where($t->id->equals(9))));
        self::assertInstanceOf(Circle::class, $odd['c'] ?? null);
        self::assertInfinite($odd['c']->radius);
    }

    #[TestDox('same() and nullIf() compare figures, NULL the same as NULL')]
    public function testSame(): void
    {
        $t = new Table('g_same', columns: ['id' => Column::integer()->primaryKey(), 'at' => Column::point()->nullable(), 'shape' => Column::geometry()->nullable()]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $this->db()->execute(new InsertQuery($t, new Values(
            ['id' => 1, 'at' => Geometry::point(1, 1), 'shape' => Geometry::point(1, 1)],
            ['id' => 2, 'at' => null, 'shape' => null],
            ['id' => 3, 'at' => Geometry::point(1, 1), 'shape' => null],
        )));
        $at = PointType::of($t->at->expression);
        $shape = GeometryType::of($t->shape->expression);
        self::assertInstanceOf(PointType::class, $at);
        self::assertInstanceOf(GeometryType::class, $shape);
        self::assertSame(
            [[true, true, false, null], [true, false, true, null], [false, true, false, null]],
            array_map(
                static fn (array $r): array => [(bool) $r['both'], (bool) $r['one'], (bool) $r['none'], $r['gone']],
                $this->db()->fetchAll(new SelectQuery([
                    'both' => $at->figure()->same($shape), 'one' => $at->same(Point::of(1, 1)), 'none' => $at->same(null), 'gone' => $at->nullIf(Point::of(1, 1)),
                ], (new Rows())->from($t)->orderBy($t->id))),
            ),
        );
    }

    #[TestDox('an empty point into a column of points of a plane is refused, not made NULL')]
    public function testEmptyPoint(): void
    {
        if ($this->driver === 'mysql') {
            $this->expectException(\InvalidArgumentException::class); // it has none: seen before the query
        }

        $t = new Table('g_empty', columns: ['id' => Column::integer()->primaryKey(), 'at' => Column::point()->nullable(), 'shape' => Column::geometry()->nullable()]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));

        if ($this->driver === 'mysql') {
            $this->db()->execute(new InsertQuery($t, new Values(['id' => 1, 'at' => Geometry::of('POINT EMPTY'), 'shape' => null])));

            return;
        }

        $this->db()->execute(new InsertQuery($t, new Values(['id' => 1, 'at' => null, 'shape' => Geometry::of('POINT EMPTY')])));
        $this->expectException(\EugeneErg\Preparer\Exception\QueryException::class);
        $this->expectExceptionMessage('not a point of a plane');
        $this->db()->execute(Sql::statement("UPDATE {$t} SET at = CAST(shape AS point)"));
    }

    #[TestDox('the columns and the spatial index are read back as ours; MySQL\'s SPATIAL index of a nullable column is refused')]
    public function testSchema(): void
    {
        $t = $this->places();
        $read = $this->db()->schema()->table('g_places');

        self::assertNotNull($read);
        self::assertSame($this->db()->compile(new CreateTable($t))->sql, $this->db()->compile(new CreateTable($read))->sql);
        $index = $this->db()->schema()->indexes('g_places')[0] ?? null;
        self::assertInstanceOf(CreateIndex::class, $index);
        self::assertTrue($index->spatial);
        self::assertSame(
            $this->db()->compile(new CreateIndex('g_places_at', $t, [$t->at], spatial: true))->sql,
            $this->db()->compile($index)->sql,
        );

        if ($this->driver === 'mysql') {
            $this->expectException(PlacementException::class);
            $this->expectExceptionMessage('takes no NULL');
        }

        $this->db()->execute(new CreateIndex('g_places_shape', $t, [$t->shape], spatial: true));
        self::assertCount(2, $this->db()->schema()->indexes('g_places'));
    }
}
