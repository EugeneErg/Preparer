<?php

declare(strict_types=1);

namespace Tests\Integration;

use DateInterval;
use DateTimeImmutable;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Range;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Union;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Source\View;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use EugeneErg\Preparer\Type\JsonType;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Tests\Connection;

/** Arrays and lists of rows inside a row of the result (docs/nested.md). */
abstract class NestedResultsTestCase extends TestCase
{
    private Connection $db;

    /** @var array{users: Table, orders: Table, items: Table} */
    private array $t;

    abstract protected static function dsn(): string;

    protected function setUp(): void
    {
        $dsn = getenv(static::dsn());

        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $this->db = new Connection(new PDO($dsn));
        $id = Column::integer()->primaryKey();
        $this->t = [
            'users' => new Table('n_users', columns: ['id' => $id, 'name' => Column::varchar(20), 'city' => Column::varchar(20)]),
            'orders' => new Table('n_orders', columns: ['id' => $id, 'user_id' => Column::integer(), 'total' => Column::decimal(10, 2), 'at' => Column::timestamp(), 'status' => Column::enum(Status::class)]),
            'items' => new Table('n_items', columns: ['id' => $id, 'order_id' => Column::integer(), 'title' => Column::varchar(20)]),
        ];
        $this->db->execute(new DropTable(array_values($this->t), ifExists: true));

        foreach ($this->t as $table) {
            $this->db->execute(new CreateTable($table));
        }

        $at = static fn (int $day): DateTimeImmutable => new DateTimeImmutable("2026-01-0$day 10:00:00.5");
        $this->db->execute(new InsertQuery($this->t['users'], new Values(['id' => 1, 'name' => 'Ann', 'city' => 'Omsk'], ['id' => 2, 'name' => 'Bob', 'city' => "O'Hara"], ['id' => 3, 'name' => 'Eve', 'city' => 'Rome'])));
        $this->db->execute(new InsertQuery($this->t['orders'], new Values(
            ['id' => 1, 'user_id' => 1, 'total' => '12.50', 'at' => $at(1), 'status' => Status::New],
            ['id' => 2, 'user_id' => 1, 'total' => '7.00', 'at' => $at(2), 'status' => Status::Paid],
            ['id' => 3, 'user_id' => 1, 'total' => '100.10', 'at' => $at(3), 'status' => Status::Sent],
            ['id' => 4, 'user_id' => 2, 'total' => '0.01', 'at' => $at(4), 'status' => Status::New],
        )));
        $this->db->execute(new InsertQuery($this->t['items'], new Values(['id' => 1, 'order_id' => 1, 'title' => 'pen'], ['id' => 2, 'order_id' => 1, 'title' => '"ink", [x]'], ['id' => 3, 'order_id' => 3, 'title' => 'ы'])));
    }

    protected function tearDown(): void
    {
        if (isset($this->t)) {
            $this->db->execute(new DropTable(array_values($this->t), ifExists: true));
        }
    }

    #[TestDox('Arrays in the list are arrays in the row, to any depth; long and alike names are no trouble')]
    public function testArrays(): void
    {
        ['users' => $u, 'orders' => $o] = $this->t;
        $q = (new Rows())->from($o)->from($u, $u->id->equals($o->user_id))->where($o->id->equals(4));
        $long = str_repeat('long', 20);

        self::assertSame([[
            'id' => 4,
            'user' => ['id' => 2, 'name' => 'Bob', 'lives' => ['city' => "O'Hara", $long => 2]],
            'user.id' => 'apart',
            'total' => '0.01',
            'pair' => [4, Status::New],
        ]], $this->db->fetchAll($q->select([
            'id' => $o->id,
            'user' => ['id' => $u->id, 'name' => $u->name, 'lives' => ['city' => $u->city, $long => $u->id]],
            'user.id' => Sql::value('apart'),
            'total' => $o->total,
            'pair' => [$o->id, $o->status],
        ])));

        $all = (new Rows())->from($o)->from($u, $u->id->equals($o->user_id)->and($u->id->equals(1)), JoinType::Left)->where($o->id->equals(4));
        self::assertSame(['user' => ['name' => null]], $this->db->fetchAll($all->select(['user' => ['name' => $u->name]]))[0]);

        $g = (new Rows())->from($o)->groupBy($o->user_id)->orderBy($o->user_id);
        self::assertSame([['user' => 1, 'orders' => ['count' => 3, 'last' => 3]], ['user' => 2, 'orders' => ['count' => 1, 'last' => 4]]], $this->db->fetchAll($g->select(['user' => $o->user_id, 'orders' => ['count' => $g->count(), 'last' => $g->max($o->id)]])));
    }

    #[TestDox('Rows of each row as a list, each value of its own type; none is an empty list')]
    public function testList(): void
    {
        ['users' => $u, 'orders' => $o, 'items' => $i] = $this->t;
        $q = (new Rows())->from($u)->orderBy($u->id);
        $own = $q->correlate((new Rows())->from($o)->where($o->user_id->equals($u->id))->orderBy($o->id, desc: true));
        $order = static fn (int $id, string $total, Status $status): array => ['id' => $id, 'sum' => ['total' => $total], 'status' => $status];

        self::assertSame([
            ['name' => 'Ann', 'orders' => [$order(3, '100.10', Status::Sent), $order(2, '7.00', Status::Paid), $order(1, '12.50', Status::New)], 'count' => 3],
            ['name' => 'Bob', 'orders' => [$order(4, '0.01', Status::New)], 'count' => 1],
            ['name' => 'Eve', 'orders' => [], 'count' => 0],
        ], $this->db->fetchAll($q->select(['name' => $u->name, 'orders' => $own->list(['id' => $o->id, 'sum' => ['total' => $o->total], 'status' => $o->status]), 'count' => $own->count()])));

        // the last two of each, and what is in them
        $q = (new Rows())->from($u)->orderBy($u->id);
        $last = (new Rows(limit: 2))->from($o)->where($o->user_id->equals($u->id))->orderBy($o->id, desc: true);
        $items = $last->correlate((new Rows())->from($i)->where($i->order_id->equals($o->id))->orderBy($i->id));
        $last = $q->correlate($last);
        self::assertSame([
            [['id' => 3, 'items' => [['title' => 'ы']]], ['id' => 2, 'items' => []]],
            [['id' => 4, 'items' => []]],
            [],
        ], array_column($this->db->fetchAll($q->select(['orders' => $last->list(['id' => $o->id, 'items' => $items->list(['title' => $i->title])])])), 'orders'));

        $q = (new Rows())->from($o)->where($o->id->equals(1));
        $items = $q->correlate($i, $i->order_id->equals($o->id));
        self::assertEqualsCanonicalizing(['pen', '"ink", [x]'], array_column((array) $this->db->fetchValue($q->select(['items' => $items->list(['title' => $i->title])])), 'title'));
    }

    #[TestDox('In strings: ROW (…) is an array, o.list(…) the rows of o')]
    public function testStrings(): void
    {
        ['users' => $u, 'orders' => $o, 'items' => $i] = $this->t;

        self::assertSame([['id' => 4, 'user' => ['id' => 2, 'lives' => ['town' => "O'Hara"]]]], $this->db->fetchAll(Sql::statement(
            "SELECT o.id, ROW(u.id, ROW(u.city AS town) AS lives) AS \"user\" FROM {$o} o JOIN {$u} u ON u.id = o.user_id WHERE o.id = 4",
        )));
        self::assertSame([
            ['name' => 'Ann', 'orders' => [['id' => 3, 'half' => '50.05', 'items' => [['title' => 'ы']]], ['id' => 2, 'half' => '3.5', 'items' => []]]],
            ['name' => 'Eve', 'orders' => []],
        ], $this->db->fetchAll(Sql::statement(
            "SELECT u.name, x.list(x.o.id, x.o.total / 2 AS half, x.i.list(x.i.title) AS items) AS orders
            FROM {$u} u CORRELATE (FROM {$o} o CORRELATE {$i} i ON i.order_id = o.id WHERE o.user_id = u.id ORDER BY o.id DESC LIMIT 2) x
            WHERE u.id <> 2 ORDER BY u.id",
        )));
        self::assertSame([['user' => ['id' => 3, 'name' => 'Eva']]], $this->db->fetchAll(Sql::statement("UPDATE {$u} SET name = 'Eva' WHERE id = 3 RETURNING ROW(id, name) AS \"user\"")));

        foreach ([
            "SELECT o.list(o.id) AS x FROM {$o} o" => 'list(…) is of rows attached by CORRELATE',
            "SELECT ROW(o.id) AS x FROM {$o} o UNION ALL SELECT o.id AS x FROM {$o} o" => 'ROW (…) of a list is an array inside a row of the result',
            "SELECT ROW(o.id + 1) AS x FROM {$o} o" => 'A computed column needs a name',
        ] as $sql => $message) {
            try {
                Sql::statement($sql); // @phpstan-ignore preparer.sqlNotLiteral (what is refused)
                self::fail($message);
            } catch (SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    #[TestDox('Every type is read in a list as it is by itself')]
    public function testTypes(): void
    {
        $t = new Table('n_types', columns: [
            'id' => Column::integer()->primaryKey(), 'f' => Column::double(), 'b' => Column::boolean(), 'raw' => Column::bytes(), 'tags' => Column::array(Column::text()), 'day' => Column::date(), 'moment' => Column::timestampTz(),
            'json' => Column::json(['n' => Column::integer()]), 'months' => Column::months(), 'time' => Column::time(), 'none' => Column::text()->nullable(), 'r' => Column::range(Column::integer()), 'set' => Column::set(['x', 'y']),
            'uuid' => Column::uuid(), 'big' => Column::bigInt(),
        ]);
        $this->db->execute(new DropTable([$t], ifExists: true));
        $this->db->execute(new CreateTable($t));

        try {
            $this->db->execute((new Rows())->insert($t, [
                'id' => 1, 'f' => 0.1 + 0.2, 'b' => true, 'raw' => "\0\xff'", 'tags' => ['a', 'б"'], 'day' => new DateTimeImmutable('2026-03-04'), 'moment' => new DateTimeImmutable('2026-03-04 05:06:07.89+03:00'),
                'json' => Sql::json(['n' => 5, 'x' => [1.50]]), 'months' => new DateInterval('P14M'), 'time' => '10:20:30', 'none' => null, 'r' => Range::of(1, 5), 'set' => ['y'],
                'uuid' => '6f1c1f6a-1b1b-4c1c-8d1d-1e1e1e1e1e1e', 'big' => PHP_INT_MAX,
            ]));
            $columns = $t->all();
            $json = $t->json;
            self::assertInstanceOf(JsonType::class, $json);
            $columns['n'] = $json->n;
            $columns['sum'] = Sql::expr("{$t->id} / 4");
            $alone = $this->db->fetchAll((new Rows())->from($t)->select($columns))[0];
            $q = new Rows();
            $own = $q->correlate($t);
            self::assertEquals([$alone], $this->db->fetchValue($q->select(['rows' => $own->list($columns)])));
            self::assertSame(PHP_INT_MAX, $alone['big']);
        } finally {
            $this->db->execute(new DropTable([$t]));
        }
    }

    #[TestDox('A query of the same list and one value more keeps its arrays: for reading in portions')]
    public function testAlso(): void
    {
        $u = $this->t['users'];
        $query = (new Rows())->from($u)->select(['user' => ['id' => $u->id]]);
        $page = $query->also('key', $u->id, (new Rows(limit: 1))->from($query->query->getListed())->orderBy($u->id));
        self::assertSame([['user' => ['id' => 1], 'key' => 1]], $this->db->fetchAll($page));

        $this->expectExceptionMessage('"user" is in the list twice.');
        $query->also('user', $u->id, $query->query);
    }

    #[TestDox('What a change returns has arrays too')]
    public function testReturning(): void
    {
        $u = $this->t['users'];
        self::assertSame([['user' => ['id' => 3, 'name' => 'Eva']]], $this->db->fetchAll(
            (new Rows())->from($u)->where($u->id->equals(3))->update($u, ['name' => 'Eva'])->select(['user' => ['id' => $u->id, 'name' => $u->name]]),
        ));
    }

    #[TestDox('Where a row is a row of a table there are no arrays; of a list nothing is counted; a type not known is told')]
    public function testRefused(): void
    {
        ['users' => $u, 'orders' => $o] = $this->t;
        $q = (new Rows())->from($u);
        $own = $q->correlate($o, $o->user_id->equals($u->id));
        $plain = new Table('n_orders');

        foreach ([
            'The list of a part of a union is of columns' => static fn () => new Union(false, $q->select(['x' => ['id' => $u->id]]), $q->select(['id' => $u->id])),
            'The list of a view is of columns' => static fn () => new View('v', $q->select(['orders' => $own->list(['id' => $o->id])])),
            '"user" of the list is an array of nothing.' => static fn () => $q->select(['user' => []]),
            '"user.x" of the list is string, not a value' => static fn () => $q->select(['user' => ['x' => 'text']]),
            '[E15] "some" is made of a list of rows' => fn () => $this->db->fetchAll($q->select(['some' => $own->list(['id' => $o->id])->isNull()])),
            '[E14] "id" of a list of rows: its type is not known' => fn () => $this->db->fetchAll(($r = new Rows())->select(['x' => $r->correlate($plain)->list(['id' => $plain->id])])),
        ] as $message => $refused) {
            try {
                $refused();
                self::fail($message);
            } catch (InvalidArgumentException|PlacementException $e) {
                self::assertStringStartsWith($message, $e->getMessage());
            }
        }
    }
}
