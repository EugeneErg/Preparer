<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Database\Connection;
use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Geometry;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Values;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** Figures (docs/geometry.md): PostGIS geometry and MySQL's own, the same values both ways. */
abstract class GeometryResultsTestCase extends TestCase
{
    private ?Connection $db = null;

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
        $read = $this->db()->fetchAll((new SelectQuery())->from($t)->orderBy($t->id)->select(['id' => $t->id, 'at' => $t->at, 'shape' => $t->shape]));

        foreach ($read as $row) {
            $id = (int) $row['id'];
            self::assertEquals(Geometry::point(37.6 + $id, 55.75, 4326), $row['at'], "at $id");
            self::assertEquals($shapes[$id], $row['shape'], "shape $id");
        }

        self::assertSame('SRID=4326;POINT(38.6 55.75)', (string) $read[0]['at']);
        self::assertSame([2], array_map(
            static fn (array $r): int => (int) $r['id'],
            $this->db()->fetchAll((new SelectQuery())->from($t)->where($t->at->equals('SRID=4326;POINT(39.6 55.75)'))->select(['id' => $t->id])),
        ));
        self::assertSame([], $this->db()->fetchAll((new SelectQuery())->from($t)->where($t->at->equals('POINT(39.6 55.75)'))->select(['id' => $t->id])), 'another SRID');

        $this->expectException(PlacementException::class);
        $this->db()->fetchAll((new SelectQuery())->from($t)->orderBy($t->shape)->select(['id' => $t->id]));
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
        $row = $this->db()->fetchOne((new SelectQuery())->from($t)->where($t->id->equals(1))->select([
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
        ]));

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
        $near = (new SelectQuery())->from($t)->where($at->withinDistance($center, 20000))->orderBy($t->id)->select(['id' => $t->id]);
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $this->db()->fetchAll($near));
        $exact = array_map(static fn (array $r): int => (int) $r['id'], $this->db()->fetchAll(
            (new SelectQuery())->from($t)->where($at->distance($center)->lessOrEquals(20000))->orderBy($t->id)->select(['id' => $t->id]),
        ));

        self::assertSame($exact, $ids);
        self::assertSame(20, count($ids));
        self::assertSame($ids, array_map(static fn (array $r): int => (int) $r['id'], $this->db()->fetchAll(
            \EugeneErg\Preparer\Sql::select("SELECT id FROM {$t} WHERE ST_DWithin(at, ST_GeomFromText('POINT(37 55.95)', 4326), 20000) ORDER BY id"),
        )));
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
