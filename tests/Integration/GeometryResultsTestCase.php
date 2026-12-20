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

        if ($this->driver === 'mysql') {
            $this->expectException(PlacementException::class);
            $this->expectExceptionMessage('takes no NULL');
        }

        $this->db()->execute(new CreateIndex('g_places_shape', $t, [$t->shape], spatial: true));
        self::assertCount(2, $this->db()->schema()->indexes('g_places'));
    }
}
