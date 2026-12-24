<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Type\StringType;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Query\SelectQuery;
use Tests\Connection;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Inet;
use EugeneErg\Preparer\Point;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Type\AbstractType;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** CAST and ->to() (docs/functions.md, Conversions): of a known type the same in both databases. */
abstract class ConversionsResultsTestCase extends TestCase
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
    }

    private function db(): Connection
    {
        return $this->db ?? throw new LogicException('No connection.');
    }

    /**
     * @template T of AbstractType
     * @param Column<T> $type
     */
    private function table(Column $type, mixed $value): Table
    {
        $table = new Table('c_values', columns: ['x' => $type->nullable()]);
        $this->db()->execute(new DropTable([$table], ifExists: true));
        $this->db()->execute(new CreateTable($table));
        $this->db()->execute((new Rows())->insert($table, ['x' => $value]));

        return $table;
    }

    private function read(Table $table, AbstractType $value): mixed
    {
        $value = ($this->db()->fetchOne(new SelectQuery(['v' => $value], (new Rows())->from($table))) ?? [])['v'] ?? null;

        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s.u') : $value;
    }

    /** @return list<array{Column<AbstractType>, mixed, Column<AbstractType>, mixed}> column, what is in it, new type, the value or null — it fails */
    private static function cases(): array
    {
        $text = Column::text();
        $int = Column::integer();
        $big = Column::bigInt();
        $dec = Column::decimal(10, 2);
        $time = Column::timestamp();

        return [
            [$text, '12', $int, 12], [$text, ' -12 ', $int, -12], [$text, '12abc', $int, null], [$text, '', $int, null],
            [$text, '2.7', $int, null], [$text, '3000000000', $int, null], [$text, '3000000000', $big, 3000000000],
            [$text, '99999999999999999999', $big, null], [$text, '40000', Column::smallInt(), null],
            [$text, '1.005', $dec, '1.01'], [$text, '1e3', $dec, '1000.00'], [$text, 'abc', $dec, null], [$text, '123456789.5', $dec, null],
            [$text, '99999999.999', $dec, null], [$text, '2.5', Column::double(), 2.5], [$text, 'x', Column::double(), null],
            [$text, 'true', Column::boolean(), true], [$text, ' Off ', Column::boolean(), false], [$text, '0', Column::boolean(), false],
            [$text, 'maybe', Column::boolean(), null],
            [$text, '2026-01-02', $time, '2026-01-02 00:00:00.000000'], [$text, '2026-01-02 03:04:05.678901', $time, '2026-01-02 03:04:05.678901'],
            [$text, '2026-01-02T03:04', $time, '2026-01-02 03:04:00.000000'], [$text, '2026-02-30', $time, null], [$text, 'now', $time, null],
            [$text, '2026-01-02 03:04:05+03', $time, null], [$text, '2026-01-02 23:04:05', Column::date(), '2026-01-02 00:00:00.000000'],
            [$text, 'abcdef', Column::varchar(3), 'abc'], [$text, '10.0.0.1', Column::inet(), Inet::of('10.0.0.1/32')],
            [Column::enum(['20', '10']), '10', $int, 10], [Column::enum(['20', 'b']), 'b', $int, null],
            [$dec, '2.50', $int, 3], [$dec, '-2.50', $int, -3], [$dec, '2.55', Column::decimal(5, 1), '2.6'], [$dec, '12345.00', Column::decimal(5, 2), null],
            [Column::decimal(20, 1), '3000000000.0', $int, null], [Column::decimal(30, 0), '99999999999999999999', $big, null],
            [Column::integer(8, unsigned: true), '18446744073709551615', $big, null], [Column::integer(8, unsigned: true), '12', $big, 12],
            [$big, 3000000000, $int, null], [$big, 5, $int, 5], [$int, 40000, Column::smallInt(), null],
            [$int, 12, $text, '12'], [$int, 5, Column::boolean(), true], [$int, 0, Column::boolean(), false], [$dec, '0.50', Column::boolean(), true],
            [Column::double(), 3.5, $int, 4], [$int, 7, Column::double(), 7.0], [$int, 7, $dec, '7.00'],
            [Column::boolean(), true, $int, 1], [Column::boolean(), false, $big, 0], [Column::boolean(), true, $dec, '1.00'],
            [Column::boolean(), false, $text, 'false'],
            [$time, '2026-01-02 03:04:05', $text, '2026-01-02 03:04:05'], [$time, '2026-01-02 03:04:05', Column::date(), '2026-01-02 00:00:00.000000'],
            [$time, '2026-01-02 03:04:05', Column::varchar(10), '2026-01-02'],
            [Column::inet(), Inet::of('10.0.0.1/8'), $text, '10.0.0.1/8'],
            [Column::json(), '12', $int, 12], [Column::json(), '1.255', $dec, '1.26'], [Column::json(), '"12"', $int, null], [Column::json(), 'true', Column::boolean(), true],
            [Column::array(Column::text()), ['1', '2'], Column::array($int), [1, 2]],
        ];
    }

    #[TestDox('of a known type: the value, or an error of the database; NULL stays NULL')]
    public function testKnown(): void
    {
        foreach (self::cases() as $i => [$column, $value, $type, $expected]) {
            $table = $this->table($column, $value);
            $name = sprintf('#%d %s → %s', $i, json_encode($value), $type->type->kind->name);

            try {
                $actual = $this->read($table, $table->x->to($type));
                self::assertNotNull($expected, $name . ' did not fail: ' . json_encode($actual));
                self::assertEquals($expected, $actual, $name);
                self::assertSame(get_debug_type($expected), get_debug_type($actual), $name);
            } catch (QueryException $e) {
                self::assertNull($expected, $name . ': ' . $e->getMessage());
            }

            if ($i % 4 === 0) {
                $table = $this->table($column, null);
                self::assertNull($this->read($table, $table->x->to($type)), $name . ' of NULL');
            }
        }
    }

    #[TestDox('of an unknown type: the database\'s own CAST; where the query depends on the type, it is asked for')]
    public function testUnknown(): void
    {
        $this->table(Column::text(), '12');
        $t = new Table('c_values');
        self::assertSame(12, $this->read($t, $t->x->toInteger()));
        self::assertSame('12.00', $this->read($t, $t->x->to(Column::decimal(10, 2))));
        self::assertSame('12', $this->read($t, $t->x->toString()));
        self::assertSame(['v' => 12], $this->db()->fetchOne(Sql::select("SELECT CAST(x AS integer) AS v FROM {$t}")));
        self::assertSame(12, $this->read($t, $t->column('x', Column::text())->to(Column::integer())));

        foreach ([Column::inet(), Column::array(Column::text())] as $type) {
            try {
                $t->x->to($type);
                self::fail($type->type->kind->name);
            } catch (PlacementException $e) {
                self::assertStringContainsString('"x", a column of unknown type', $e->getMessage());
            }
        }

        $this->expectException(PlacementException::class);
        Sql::select("SELECT CAST(x AS inet) AS v FROM {$t}");
    }

    #[TestDox('any value is made a boolean without its type, the same in both databases')]
    public function testUnknownBoolean(): void
    {
        $t = new Table('c_values');

        foreach ([
            [Column::integer(), 5, true], [Column::integer(), 0, false], [Column::integer(), -1, true], [Column::bigInt(), 3000000000, true],
            [Column::decimal(5, 1), '0.5', true], [Column::decimal(5, 1), '0.0', false], [Column::double(), 1e-9, true], [Column::double(), 0.0, false],
            [Column::boolean(), true, true], [Column::boolean(), false, false], [Column::bits(1), 1, true], [Column::bits(1), 0, false],
            [Column::text(), 'true', true], [Column::text(), 'FALSE', false], [Column::text(), ' yes ', true], [Column::text(), '0', false], [Column::text(), '2', true],
            [Column::enum(['no', 'yes']), 'no', false], [Column::json(), 'true', true], [Column::json(), 'false', false],
            [Column::text(), 'abc', 'fails'], [Column::text(), '', 'fails'], [Column::date(), '2026-01-02', 'fails'], [Column::integer(), null, null],
        ] as [$column, $value, $expected]) {
            $this->table($column, $value);

            try {
                $actual = [$this->read($t, $t->x->toBoolean()), ($this->db()->fetchOne(Sql::select("SELECT CAST(x AS boolean) AS v FROM {$t}")) ?? [])['v'] ?? null];
            } catch (QueryException) {
                $actual = ['fails', 'fails'];
            }

            self::assertSame([$expected, $expected], $actual, json_encode($value) . ' of ' . $column->type->kind->name);
        }
    }

    #[TestDox('values written in the query are what they are, not their text')]
    public function testLiterals(): void
    {
        foreach ([
            'CAST(2.5 AS integer)' => 3, 'CAST(-2.5 AS integer)' => -3, 'CAST(true AS text)' => 'true', 'CAST(false AS text)' => 'false',
            "CAST('12' AS integer)" => 12, "CAST('1.005' AS numeric(10, 2))" => '1.01', "CAST('abc' AS varchar(2))" => 'ab', 'CAST(true AS integer)' => 1,
            'CAST(3000000000 AS bigint)' => 3000000000, 'CAST(1 AS boolean)' => true, "CAST('no' AS boolean)" => false,
        ] as $sql => $expected) {
            $query = 'SELECT ' . $sql . ' AS v';
            self::assertSame(['v' => $expected], $this->db()->fetchOne(Sql::select($query)), $sql);
        }

        $this->expectException(QueryException::class);
        $this->db()->fetchOne(Sql::select("SELECT CAST('12abc' AS integer) AS v"));
    }

    #[TestDox('what cannot be converted is an error before the database')]
    public function testImpossible(): void
    {
        $t = new Table('t', columns: ['at' => Column::point(), 'd' => Column::timestamp(), 'n' => Column::integer(), 's' => Column::text(), 'j' => Column::json()]);

        foreach ([
            static fn () => $t->at->to(Column::timestamp()), static fn () => $t->at->to(Column::text()), static fn () => $t->d->to(Column::integer()),
            static fn () => $t->n->to(Column::timestamp()), static fn () => $t->s->to(Column::point()), static fn () => $t->s->to(Column::timestampTz()),
            static fn () => $t->s->to(Column::integer(unsigned: true)), static fn () => $t->j->to(Column::timestamp()), static fn () => $t->n->to(Column::array(Column::text())),
        ] as $i => $call) {
            try {
                $call();
                self::fail('#' . $i);
            } catch (LogicException $e) {
                self::assertStringNotContainsString('No rendering', $e->getMessage());
            }
        }

        foreach (["CAST(s AS signed)" => 'CAST(x AS integer)', 'CAST(s AS integer(3))' => 'Sizes go with'] as $sql => $message) {
            try {
                $query = 'SELECT ' . $sql . ' AS v FROM t';
                Sql::select($query);
                self::fail($sql);
            } catch (\EugeneErg\Preparer\Syntax\SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    #[TestDox('Computed text beside a column and a string: case counts, a column of any collation is compared by its own rules')]
    public function testComputedText(): void
    {
        $db = $this->db();
        $columns = ['id' => Column::integer(), 'name' => Column::text(), 'doc' => Column::json(['name' => Column::text()]), 'tags' => Column::array(Column::text())];
        $t = new Table('c_texts', columns: $columns);
        $db->execute(new \EugeneErg\Preparer\Ddl\DropTable([$t], ifExists: true));
        $db->execute(new \EugeneErg\Preparer\Ddl\CreateTable($t));

        foreach (['ann', 'Bob', 'ANN', '4'] as $i => $name) {
            $db->execute((new Rows())->insert($t, ['id' => $i + 1, 'name' => $name, 'doc' => json_encode(['name' => $name]), 'tags' => [$name]]));
        }

        $texts = [
            'a member' => $t->doc->name,
            'a path' => $t->doc->path('name')->value(SqlType::String),
            'an element' => $t->tags->at(1),
            'a cast' => $t->name->to(Column::varchar(9)),
        ];
        $ids = static fn (Rows $rows): array => array_column($db->fetchAll($rows->select(['id' => $t->id])), 'id');

        foreach ($texts as $what => $text) {
            self::assertInstanceOf(StringType::class, $text);
            self::assertSame([3], $ids((new Rows())->from($t)->where($text->equals('ANN'))), $what);
            $q = (new Rows())->from($t)->groupBy($text);
            self::assertCount(4, $db->fetchAll($q->select(['n' => $q->count()])), $what);
            $u = $t->copy();
            self::assertSame([1, 2, 3, 4], $ids((new Rows())->from($t)->from($u, $u->name->equals($text))->orderBy($t->id)), $what);
        }

        // a number as text; through a query of its own
        $u = $t->copy();
        self::assertSame([4], $ids((new Rows())->from($t)->from($u, $u->name->equals($t->id->toString()))));
        $first = (new Rows(limit: 10))->from($u);
        self::assertSame([4], $ids((new Rows())->from($t)->from($first, $u->id->toString()->equals($t->name))));
        $db->execute(new \EugeneErg\Preparer\Ddl\DropTable([$t]));
    }
}
