<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Box;
use EugeneErg\Preparer\Database\Connection;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Geometry;
use EugeneErg\Preparer\Inet;
use EugeneErg\Preparer\Point;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\UpdateQuery;
use EugeneErg\Preparer\Range;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use EugeneErg\Preparer\Type\AbstractType;
use InvalidArgumentException;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** new Table('name') without columns: the type is said where a column is read or written (docs/ddl.md). */
abstract class TypedColumnsResultsTestCase extends TestCase
{
    private ?Connection $db = null;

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
        $this->db = new Connection($pdo);
        $table = new Table('u_places', columns: self::columns());
        $this->db->execute(new DropTable([$table], ifExists: true));
        $this->db->execute(new CreateTable($table));
        $this->db->execute((new InsertQuery($table))->set(['id' => 1, ...array_map(static fn (array $v): mixed => $v[0], self::values())]));
    }

    private function db(): Connection
    {
        return $this->db ?? throw new LogicException('No connection.');
    }

    /** @return array<string, Column<AbstractType>> */
    private static function columns(): array
    {
        return [
            'id' => Column::integer()->primaryKey(),
            'at' => Column::point(),
            'area' => Column::box(),
            'place' => Column::geometry('Point', 4326),
            'tags' => Column::array(Column::text()),
            'span' => Column::range(Column::integer()),
            'ip' => Column::inet(),
            'mood' => Column::enum(['ok', 'bad']),
            'opts' => Column::set(['a', 'b']),
            'doc' => Column::json(),
            'moment' => Column::timestampTz(),
            'price' => Column::decimal(10, 2),
            'mask' => Column::bits(5),
        ];
    }

    /** @return array<string, array{mixed, mixed}> what is there first, what is written then */
    private static function values(): array
    {
        return [
            'at' => [Point::of(1, 2), Point::of(3, 4)],
            'area' => [Box::of([0, 0], [1, 1]), Box::of([0, 0], [2, 3])],
            'place' => [Geometry::point(30, 50, 4326), Geometry::point(31, 51, 4326)],
            'tags' => [['x', 'y'], ['z']],
            'span' => [Range::of(1, 5), Range::of(2, 3)],
            'ip' => [Inet::of('10.0.0.1/8'), Inet::of('10.0.0.2/8')],
            'mood' => ['ok', 'bad'],
            'opts' => [['a'], ['b']],
            'doc' => ['{"k": 1}', '{"k": 2}'],
            'moment' => [new \DateTimeImmutable('2026-01-01 00:00:00+03'), new \DateTimeImmutable('2026-01-02 00:00:00+03')],
            'price' => ['1.50', '2.50'],
            'mask' => [5, 6],
        ];
    }

    private function read(Table $table, AbstractType $value): mixed
    {
        return ($this->db()->fetchOne((new SelectQuery())->from($table)->select(['v' => $value])) ?? [])['v'] ?? null;
    }

    #[TestDox('a column with its type said is read and written as one of a described table')]
    public function testSameAsDescribed(): void
    {
        $described = new Table('u_places', columns: self::columns());
        $bare = new Table('u_places');

        foreach (self::values() as $name => [$first, $second]) {
            $type = self::columns()[$name];
            $was = $this->read($described, $described->{$name});
            self::assertNotNull($was, $name);
            self::assertEquals($was, $this->read($bare, $bare->column($name, $type)), $name);

            self::assertSame(1, $this->db()->execute((new UpdateQuery($bare))->set([$name => $type->value($second)])), $name);
            $now = $this->read($described, $described->{$name});
            self::assertNotEquals($was, $now, $name);
            self::assertEquals($now, $this->read($bare, $bare->column($name, $type)), $name);
        }
    }

    #[TestDox('functions of the type work, in objects, in a string and through a subquery')]
    public function testFunctions(): void
    {
        $t = new Table('u_places');
        $at = $t->column('at', Column::point());

        self::assertEquals(1, $this->read($t, $at->x()));
        self::assertEquals(5, $this->read($t, $at->distance(Point::of(4, 6))));
        self::assertEquals(2, $this->read($t, $t->column('tags', Column::array(Column::text()))->count()));
        self::assertEqualsWithDelta(71695, $this->read($t, $t->column('place', Column::geometry('Point', 4326))->distance(Geometry::point(31, 50, 4326))), 1);
        self::assertEquals(['v' => 1], $this->db()->fetchOne(Sql::select("SELECT ST_X({$at}) AS v FROM {$t} WHERE {$at} = {$at}")));

        $inner = (new SelectQuery())->from($t)->select(['at' => $at]);
        self::assertEquals(['v' => 2], $this->db()->fetchOne((new SelectQuery())->from($inner)->select(['v' => $at->y()])));
    }

    #[TestDox('without the type: the value comes as the database gave it, a function is an error before the database')]
    public function testUnknown(): void
    {
        $t = new Table('u_places');
        self::assertNotNull($this->read($t, $t->at));

        foreach ([
            'x() is called on "at"' => static fn () => $t->at->x(), // @phpstan-ignore method.notFound
            'A figure is written into "at"' => fn () => $this->db()->execute((new UpdateQuery($t))->set(['at' => Point::of(1, 2)])),
            'A figure is written into "area"' => fn () => $this->db()->execute((new UpdateQuery($t))->set(['area' => Box::of([0, 0], [1, 1])])),
        ] as $message => $call) {
            try {
                $call();
                self::fail($message);
            } catch (PlacementException $e) {
                self::assertStringContainsString($message, $e->getMessage());
                self::assertStringContainsString('E14', $e->getMessage());
            }
        }

        $this->expectException(SyntaxException::class);
        $this->expectExceptionMessage('The type of this one is not known');
        Sql::select("SELECT ST_X({$t}.at) AS v FROM {$t}");
    }

    #[TestDox('a date of PHP and a column of unknown type: with a time zone or without is said, not guessed')]
    public function testDates(): void
    {
        $t = new Table('u_places');
        $date = new \DateTimeImmutable('2026-01-01 00:00:00+03');
        $moment = $t->column('moment', Column::timestampTz());

        foreach ([
            'written into "moment"' => fn () => $this->db()->execute((new UpdateQuery($t))->set(['moment' => $date])),
            'inserted' => fn () => $this->db()->execute((new InsertQuery($t))->set(['moment' => $date])),
            'equals' => fn () => $this->read($t, $t->moment->equals($date)),
            'greater' => fn () => $this->read($t, $t->moment->greater(Sql::value($date))),
            'in' => fn () => $this->read($t, $t->moment->in($date)),
            'between' => fn () => $this->read($t, $t->moment->between($date, $date)),
            'same' => fn () => $this->read($t, $t->moment->same($date)),
        ] as $name => $call) {
            try {
                $call();
                self::fail($name);
            } catch (PlacementException $e) {
                self::assertStringContainsString('"moment", a column of unknown type', $e->getMessage(), $name);
            }
        }

        self::assertSame(1, $this->db()->execute((new UpdateQuery($t))->set(['moment' => Column::timestampTz()->value($date->modify('+1 day'))])));
        self::assertTrue($this->read($t, $moment->equals($date->modify('+1 day'))));
        self::assertTrue($this->read($t, $moment->equals($date->modify('+1 day')->setTimezone(new \DateTimeZone('UTC')))));
        self::assertNotNull($this->read($t, $t->moment->greater('2025-01-01 00:00:00'))); // a text is as written
    }

    #[TestDox('a described table knows its columns: another type is an error, the same one is not')]
    public function testDescribed(): void
    {
        $t = new Table('u_places', columns: self::columns());
        self::assertEquals(Point::of(1, 2), $this->read($t, $t->column('at', Column::point())));
        self::assertSame(['a'], $this->read($t, $t->column('opts', Column::set(['a', 'b']))));

        foreach ([
            static fn () => $t->column('at', Column::box()),
            static fn () => $t->column('nowhere', Column::box()),
            fn () => $this->db()->execute((new UpdateQuery($t))->set(['at' => Column::box()->value(Box::of([0, 0], [1, 1]))])),
        ] as $call) {
            try {
                $call();
                self::fail('Another type.');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('u_places', $e->getMessage());
            }
        }
    }

    #[TestDox('a wrong type is found by the database; a typed value stands only in set()')]
    public function testWrong(): void
    {
        $t = new Table('u_places');

        try {
            $this->read($t, $t->column('at', Column::point())->equals(Column::point()->value(Point::of(1, 2))));
            self::fail('A typed value in a condition.');
        } catch (LogicException $e) {
            self::assertStringContainsString('stands alone in set()', $e->getMessage());
        }

        $this->expectException(QueryException::class);
        $this->read($t, $t->column('ip', Column::point())->x());
    }
}
