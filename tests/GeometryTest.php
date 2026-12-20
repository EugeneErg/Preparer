<?php

declare(strict_types=1);

namespace Tests;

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

    #[TestDox('Refused: an open ring, a short line, a latitude past 90 on the Earth, a figure with Z')]
    public function testRefused(): void
    {
        foreach ([
            static fn (): Geometry => Geometry::of('POLYGON((0 0, 1 0, 1 1, 0 1))'),
            static fn (): Geometry => Geometry::of('LINESTRING(0 0)'),
            static fn (): Geometry => Geometry::of('SRID=4326;POINT(10 95)'),
            static fn (): Geometry => Geometry::fromDatabase('01e9030000000000000000f03f00000000000000400000000000000840'),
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
}
