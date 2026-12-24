<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Geometry;
use EugeneErg\Preparer\Sql;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** Figures in PHP (docs/geometry.md): WKT in, WKB out and back, what each database returns. */
final class GeometryTest extends TestCase
{
    #[TestDox('WKT is read and written back; WKB goes there and back; both databases\' bytes are read, x before y')]
    public function testRoundTrip(): void
    {
        foreach ([
            'POINT(37.6 55.75)', 'LINESTRING(0 0, 1 1.5)', 'POLYGON((0 0, 4 0, 4 4, 0 0), (1 1, 2 1, 2 2, 1 1))', 'MULTIPOINT(1 2, 3 4)',
            'MULTILINESTRING((0 0, 1 1), (2 2, 3 3))', 'MULTIPOLYGON(((0 0, 1 0, 1 1, 0 0)))', 'GEOMETRYCOLLECTION(POINT(1 2), LINESTRING(0 0, 1 1))',
            'POINT EMPTY', 'GEOMETRYCOLLECTION EMPTY', 'POINT(0.0000001 -2.5)',
        ] as $wkt) {
            $figure = Geometry::of($wkt);
            self::assertSame($wkt, $figure->wkt());
            self::assertEquals($figure, Geometry::fromDatabase($figure->wkb()));
        }

        self::assertSame('MULTIPOINT(1 2, 3 4)', Geometry::of('MULTIPOINT((1 2), (3 4))')->wkt());
        self::assertSame('SRID=4326;POINT(37.6 55.75)', (string) Geometry::fromDatabase((string) hex2bin('E61000000101000000CDCCCCCCCCCC42400000000000E04B40')));
        self::assertSame('SRID=4326;POINT(37.6 55.75)', (string) Geometry::fromDatabase('0101000020E6100000CDCCCCCCCCCC42400000000000E04B40'));
    }

    #[TestDox('A height and a measure: WKT and WKB of the standard, PostGIS\'s EWKB')]
    public function testDimensions(): void
    {
        foreach ([
            'POINT Z (1 2 3)', 'POINT M (1 2 3)', 'POINT ZM (1 2 3 4)', 'LINESTRING Z (0 0 1, 1 1 2)', 'POLYGON Z ((0 0 1, 4 0 1, 4 4 1, 0 0 1))',
            'MULTIPOINT M (1 2 3, 4 5 6)', 'MULTILINESTRING ZM ((0 0 0 0, 1 1 1 1))', 'MULTIPOLYGON Z (((0 0 1, 4 0 1, 4 4 1, 0 0 1)))',
            'GEOMETRYCOLLECTION Z (POINT Z (1 2 3), LINESTRING Z (0 0 1, 1 1 2))', 'POINT Z EMPTY',
        ] as $wkt) {
            $figure = Geometry::of($wkt);
            self::assertSame($wkt, $figure->wkt());
            self::assertEquals($figure, Geometry::fromDatabase($figure->wkb()));
        }

        $point = Geometry::point(1, 2, 4326, z: 3, m: 4);
        self::assertEquals($point, Geometry::fromDatabase('01010000e0e6100000000000000000f03f000000000000004000000000000008400000000000001040'));
        self::assertSame([1.0, 2.0, 3.0, 4.0], [$point->x(), $point->y(), $point->z(), $point->m()]);
        self::assertSame([null, 3.0], [Geometry::point(1, 2, m: 3)->z(), Geometry::point(1, 2, m: 3)->m()]);
        self::assertSame('POINT Z (1 2 3)', Geometry::of('POINT(1 2 3)')->wkt()); // as PostGIS reads it
        self::assertSame('LINESTRING Z (0 0 1, 1 1 2)', Geometry::lineString([[0, 0, 1], [1, 1, 2]])->wkt());
    }

    #[TestDox('A circle and an endless line: as PostgreSQL writes them, a line through two points')]
    public function testRound(): void
    {
        self::assertSame('<(1,2.5),3>', (string) \EugeneErg\Preparer\Circle::fromDatabase('<(1,2.5),3>'));
        self::assertEquals(\EugeneErg\Preparer\Circle::of([1, 2], 3), \EugeneErg\Preparer\Circle::of(\EugeneErg\Preparer\Point::of(1, 2), 3));
        self::assertSame('{1,-2,0.5}', (string) \EugeneErg\Preparer\Line::fromDatabase('{1,-2,0.5}'));
        $line = \EugeneErg\Preparer\Line::through([1, 1], [3, 5]);
        self::assertSame([0.0, 0.0], [$line->a * 1 + $line->b * 1 + $line->c, $line->a * 3 + $line->b * 5 + $line->c]);
    }

    #[TestDox('Refused: an open ring, a short line, a latitude past 90 on the Earth, points of two dimensions')]
    public function testRefused(): void
    {
        foreach ([
            static fn (): Geometry => Geometry::of('POLYGON((0 0, 1 0, 1 1, 0 1))'),
            static fn (): Geometry => Geometry::of('LINESTRING(0 0)'),
            static fn (): Geometry => Geometry::of('SRID=4326;POINT(10 95)'),
            static fn (): Geometry => Geometry::of('LINESTRING(0 0, 1 1 1)'),
            static fn (): Geometry => Geometry::of('POINT Z (1 2)'),
            static fn (): Geometry => Geometry::lineString([[0, 0], [1, 1]], 0, \EugeneErg\Preparer\Enum\Dimension::XYZ),
            static fn (): Geometry => Geometry::of('GEOMETRYCOLLECTION(POINT Z (1 2 3), POINT(1 2))'),
        ] as $i => $make) {
            try {
                $make();
                self::fail('refused #' . $i);
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[TestDox('geometry(Point, 4326): PostGIS geometry with the Earth\'s bounds kept; MySQL POINT SRID 4326')]
    public function testColumns(): void
    {
        $create = Sql::statement('CREATE TABLE v (a geometry(Point, 4326) NOT NULL, b geometry NULL)');

        self::assertSame(
            'CREATE TABLE "v" ("a" geometry(Point, 4326) NOT NULL CONSTRAINT "v_a_type" CHECK (ST_XMin("a") >= -180 AND ST_XMax("a") <= 180 AND ST_YMin("a") >= -90 AND ST_YMax("a") <= 90), "b" geometry)',
            (new PostgresCompiler())->compile($create)->sql,
        );
        self::assertSame('CREATE TABLE `v` (`a` POINT SRID 4326 NOT NULL, `b` GEOMETRY)', (new MySqlCompiler())->compile($create)->sql);
    }

    #[TestDox('Functions: the string\'s ST_… are the objects\' SQL; on the Earth PostgreSQL measures by geography, a column of any SRID chooses when run')]
    public function testFunctions(): void
    {
        $t = new \EugeneErg\Preparer\Source\Table('places', columns: [
            'at' => \EugeneErg\Preparer\Schema\Column::geometry('Point', 4326),
            'shape' => \EugeneErg\Preparer\Schema\Column::geometry(),
        ]);
        $at = \EugeneErg\Preparer\Type\GeometryType::of($t->at->expression);
        $shape = \EugeneErg\Preparer\Type\GeometryType::of($t->shape->expression);
        self::assertInstanceOf(\EugeneErg\Preparer\Type\GeometryType::class, $at);
        self::assertInstanceOf(\EugeneErg\Preparer\Type\GeometryType::class, $shape);
        $objects = new SelectQuery([
            'd' => $at->distance(Geometry::point(30.3, 59.94, 4326)),
            'a' => $shape->area(),
            'c' => $shape->contains(Geometry::of('POINT(1 1)')),
        ], (new \EugeneErg\Preparer\Source\Rows())->from($t));
        $string = Sql::select("SELECT ST_Distance(at, ST_GeomFromText('POINT(30.3 59.94)', 4326)) AS d, ST_Area(shape) AS a, ST_Contains(shape, ST_GeomFromText('POINT(1 1)')) AS c FROM {$t}");

        foreach ([new PostgresCompiler(), new MySqlCompiler()] as $compiler) {
            self::assertSame($compiler->compile($objects)->sql, $compiler->compile($string)->sql);
        }

        $pg = (new PostgresCompiler())->compile($objects)->sql;
        self::assertStringContainsString('ST_Distance(CAST("t1"."at" AS geography), CAST(ST_GeomFromWKB(', $pg);
        self::assertStringContainsString('CASE WHEN ST_SRID("t1"."shape") = 4326 THEN ST_Area(CAST("t1"."shape" AS geography)) ELSE ST_Area("t1"."shape") END', $pg);
        self::assertStringContainsString('ST_X(ST_SRID(`t1`.`at`, 0))', (new MySqlCompiler())->compile(new SelectQuery(['x' => $at->x()], (new \EugeneErg\Preparer\Source\Rows())->from($t)))->sql);
    }

    #[TestDox('point in the string is PostgreSQL\'s own point; = by its text, its functions without PostGIS')]
    public function testPlanePoint(): void
    {
        $create = Sql::statement('CREATE TABLE v (at point NOT NULL)');
        self::assertInstanceOf(\EugeneErg\Preparer\Ddl\CreateTable::class, $create);
        self::assertSame('CREATE TABLE "v" ("at" point NOT NULL)', (new PostgresCompiler())->compile($create)->sql);
        self::assertSame('CREATE TABLE `v` (`at` POINT SRID 0 NOT NULL)', (new MySqlCompiler())->compile($create)->sql);

        $t = $create->table;
        $sql = (new PostgresCompiler())->compile(Sql::select("SELECT ST_X(at) AS x FROM {$t} WHERE at = ST_GeomFromText('POINT(1 2)') AND ST_DWithin(at, ST_GeomFromText('POINT(1 2)'), 5)"))->sql;
        self::assertStringNotContainsString('ST_', $sql);
        self::assertStringContainsString('CAST("t1"."at" AS text) = CAST(point(', $sql);
        self::assertStringContainsString('"t1"."at" <@ circle(', $sql, 'the column itself, for its index');
        self::assertSame('POINT(0.30000000000000004 1)', \EugeneErg\Preparer\Point::fromDatabase('(0.30000000000000004,1)')->geometry()->wkt());
        self::assertSame('(1,2.5)', (string) \EugeneErg\Preparer\Point::of(1, 2.5));
    }

    #[TestDox('A solid polygon: vertices once each, a closed outline taken as such; polygon in the string is it, geometry(Polygon, 0) the standard\'s; = without PostGIS')]
    public function testSolidPolygon(): void
    {
        $solid = \EugeneErg\Preparer\SolidPolygon::of([[0, 0], [4, 0], [4, 4]]);
        self::assertEquals($solid, \EugeneErg\Preparer\SolidPolygon::of([[0, 0], [4, 0], [4, 4], [0, 0]]));
        self::assertSame('((0,0),(4,0),(4,4))', (string) $solid);
        self::assertEquals($solid, \EugeneErg\Preparer\SolidPolygon::fromDatabase('((0,0),(4,0),(4,4))'));
        self::assertSame('POLYGON((0 0, 4 0, 4 4, 0 0))', $solid->geometry()->wkt());

        $create = Sql::statement('CREATE TABLE v (a polygon NOT NULL, b geometry(Polygon, 0) NULL)');
        self::assertInstanceOf(\EugeneErg\Preparer\Ddl\CreateTable::class, $create);
        self::assertStringStartsWith('CREATE TABLE "v" ("a" polygon NOT NULL, "b" geometry(Polygon', (new PostgresCompiler())->compile($create)->sql);
        self::assertStringContainsString('`a` POLYGON SRID 0 NOT NULL CONSTRAINT `v_a_type` CHECK (ST_NumInteriorRings(`a`) = 0), `b` POLYGON SRID 0', (new MySqlCompiler())->compile($create)->sql);

        $a = \EugeneErg\Preparer\Type\SolidPolygonType::of($create->table->a->expression);
        self::assertInstanceOf(\EugeneErg\Preparer\Type\SolidPolygonType::class, $a);
        $sql = (new PostgresCompiler())->compile(new SelectQuery(['a' => $create->table->a], (new \EugeneErg\Preparer\Source\Rows())->from($create->table)->where($a->equals($solid))))->sql;
        self::assertStringNotContainsString('ST_', $sql);
        self::assertStringNotContainsString('geometry', $sql);

        $this->expectException(\InvalidArgumentException::class);
        \EugeneErg\Preparer\SolidPolygon::of([[0, 0], [4, 0], [0, 0]]);
    }

    #[TestDox('path and lseg in the string; a path back at its start is not a closed one; PostgreSQL\'s texts of both')]
    public function testPathsAndSegments(): void
    {
        $corner = [[0, 0], [4, 0], [4, 3]];
        $open = \EugeneErg\Preparer\Path::open($corner);
        $closed = \EugeneErg\Preparer\Path::closed($corner);
        self::assertSame(['[(0,0),(4,0),(4,3)]', '((0,0),(4,0),(4,3))'], [(string) $open, (string) $closed]);
        self::assertEquals([$open, $closed], [\EugeneErg\Preparer\Path::fromDatabase((string) $open), \EugeneErg\Preparer\Path::fromDatabase((string) $closed)]);
        self::assertSame('LINESTRING(0 0, 4 0, 4 3, 0 0)', $closed->geometry()->wkt());
        self::assertFalse(\EugeneErg\Preparer\Path::ofGeometry($closed->geometry())->closed);
        self::assertSame('[(0,0),(3,4)]', (string) \EugeneErg\Preparer\Segment::of([0, 0], [3, 4]));

        $create = Sql::statement('CREATE TABLE v (a path NULL, b lseg NULL)');
        self::assertSame('CREATE TABLE "v" ("a" path, "b" lseg)', (new PostgresCompiler())->compile($create)->sql);
        self::assertStringContainsString('`b` LINESTRING SRID 0', (new MySqlCompiler())->compile($create)->sql);

        $this->expectException(\InvalidArgumentException::class);
        \EugeneErg\Preparer\Path::open([[0, 0]]);
    }

    #[TestDox('A box: two opposite corners in any order; PostgreSQL\'s text, one of no width read too; box in the string')]
    public function testBoxes(): void
    {
        $box = \EugeneErg\Preparer\Box::of([4, 0], [0, 5]);
        self::assertSame('(4,5),(0,0)', (string) $box);
        self::assertEquals($box, \EugeneErg\Preparer\Box::fromDatabase('(4,5),(0,0)'));
        self::assertSame('POLYGON((0 0, 4 0, 4 5, 0 5, 0 0))', $box->geometry()->wkt());
        self::assertSame([0.0, 0.0], \EugeneErg\Preparer\Box::fromDatabase('(0,5),(0,0)')->min);
        $create = Sql::statement('CREATE TABLE v (a box NULL)');
        self::assertSame('CREATE TABLE "v" ("a" box)', (new PostgresCompiler())->compile($create)->sql);
        self::assertStringContainsString('CHECK (`a` = ST_Envelope(`a`))', (new MySqlCompiler())->compile($create)->sql);

        $this->expectException(\InvalidArgumentException::class);
        \EugeneErg\Preparer\Box::of([0, 0], [0, 5]);
    }
}
