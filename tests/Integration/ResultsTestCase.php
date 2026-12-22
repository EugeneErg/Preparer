<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Compiler\Compiler;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Union;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Database\Connection;
use EugeneErg\Preparer\Database\QueryException;
use EugeneErg\Preparer\Database\RowMapper;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Type\NumericType;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Runs the compiled SQL of the placement cases on a real database and checks the rows, not the text.
 * The same cases and the same data for every dialect; values are compared as strings (NULL stays NULL),
 * so driver typing does not matter.
 */
abstract class ResultsTestCase extends TestCase
{
    /** @var array<class-string, PDO|null> */
    private static array $connections = [];

    abstract protected static function connect(): ?PDO;

    abstract protected static function createTables(PDO $pdo): void;

    abstract protected function compiler(): Compiler;

    public static function setUpBeforeClass(): void
    {
        $pdo = static::connect();

        if ($pdo !== null) {
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            static::createTables($pdo);
            $pdo->exec(<<<'SQL'
                INSERT INTO users VALUES (1, 'Ann'), (2, 'Bob'), (3, 'Cid');
                INSERT INTO orders VALUES
                    (10, 1, 5, 'paid', '2026-01-01'), (11, 1, 7, 'new', '2026-02-01'),
                    (12, 1, 9, 'paid', '2026-03-01'), (20, 2, 4, 'paid', '2026-01-15');
                INSERT INTO payments VALUES (100, 1), (101, 1);
                INSERT INTO order_items VALUES (12, 501), (12, 502), (20, 601);
                INSERT INTO employees VALUES (1, 'Boss', NULL), (2, 'Dev', 1);
                INSERT INTO clients VALUES ('Acme', 'a@acme.test');
                INSERT INTO partners VALUES ('Bolt', '7701');
                INSERT INTO events VALUES (1, '2026-03-15 10:20:30');
                SQL);
        }

        self::$connections[static::class] = $pdo;
    }

    protected function setUp(): void
    {
        if ((self::$connections[static::class] ?? null) === null) {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }
    }

    #[TestDox('C1. Paid orders')]
    public function testC1(): void
    {
        $orders = new Table('orders');
        $paid = (new SelectQuery())->from($orders)->where($orders->getString('status')->equals('paid'));
        $q = (new SelectQuery())->from($paid)->select(['id' => $orders->getInteger('id')]);

        self::assertSame([['10'], ['12'], ['20']], $this->rows($q));
    }

    #[TestDox('USING: the common column once, of whichever side has the row; names of the query around from inside')]
    public function testUsing(): void
    {
        $u = new Table('users', columns: ['id' => Column::integer(), 'name' => Column::text()]);
        $e = new Table('employees', columns: ['id' => Column::integer(), 'boss_id' => Column::integer()]);

        self::assertSame([['1', 'Ann', null], ['2', 'Bob', '1'], ['3', 'Cid', null]], $this->rows(Sql::select("SELECT * FROM {$u} u LEFT JOIN {$e} e USING (id) ORDER BY id")));
        self::assertSame([['1', 'Ann'], ['2', 'Bob'], ['3', 'Cid']], $this->rows(Sql::select("SELECT id, name FROM {$e} e RIGHT JOIN {$u} u USING (id) ORDER BY id")));
        self::assertSame([['Bob']], $this->rows(Sql::select("SELECT name FROM {$u} u WHERE EXISTS (SELECT 1 FROM {$e} e WHERE e.id = u.id AND boss_id = 1 AND name <> 'Ann')")));
        self::assertSame([['1'], ['2']], $this->rows(Sql::select("SELECT id FROM {$u} u JOIN {$e} e USING (id) JOIN {$e->copy()} m USING (id) GROUP BY id ORDER BY id")));
    }

    #[TestDox('A joined subquery tied to the table beside it only inside EXISTS, IN or a value of its own')]
    public function testDeepLink(): void
    {
        self::assertSame([['Ann', '10'], ['Ann', '11'], ['Ann', '12'], ['Bob', '20']], $this->rows(Sql::select(
            'SELECT u.name, x.id FROM users u JOIN (SELECT o.id FROM orders o WHERE EXISTS (SELECT 1 FROM orders z WHERE z.id = o.id AND z.user_id = u.id)) x',
        )));
        self::assertSame([['Ann', '10'], ['Ann', '11'], ['Ann', '12'], ['Bob', '20']], $this->rows(Sql::select(
            'SELECT u.name, x.id FROM users u JOIN (SELECT o.id FROM orders o WHERE o.id IN (SELECT z.id FROM orders z WHERE z.user_id = u.id)) x',
        )));
        self::assertSame([['Ann', '3'], ['Bob', '1'], ['Cid', '0']], $this->rows(Sql::select(
            'SELECT u.name, x.n FROM users u JOIN (SELECT p.id, (SELECT COUNT(*) FROM orders z WHERE z.user_id = u.id) n FROM users p WHERE p.id = 1) x',
        )));
        self::assertSame([['Ann', '12'], ['Bob', '20'], ['Cid', null]], $this->rows(Sql::select(
            'SELECT u.name, x.id FROM users u LEFT JOIN (SELECT o.id FROM orders o WHERE o.user_id = u.id AND NOT EXISTS (SELECT 1 FROM orders z WHERE z.user_id = u.id AND z.total > o.total)) x',
        )));
    }

    #[TestDox('C3. Users joined with their orders (decorrelated)')]
    public function testC3(): void
    {
        $users = new Table('users');
        $orders = new Table('orders');
        $ordersQ = (new SelectQuery())
            ->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')));
        $q = (new SelectQuery())->from($users)->from($ordersQ)
            ->select(['name' => $users->getString('name'), 'total' => $orders->getNumeric('total')]);

        self::assertSame([['Ann', '5'], ['Ann', '7'], ['Ann', '9'], ['Bob', '4']], $this->rows($q));
    }

    #[TestDox('C4. The last order of each user (LATERAL)')]
    public function testC4(): void
    {
        $users = new Table('users');
        $orders = new Table('orders');
        $last = (new SelectQuery(limit: 1))
            ->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')))
            ->orderBy($orders->getString('created_at'), desc: true);
        $q = (new SelectQuery())->from($users)->from($last)
            ->select(['name' => $users->getString('name'), 'last' => $orders->getInteger('id')]);

        self::assertSame([['Ann', '12'], ['Bob', '20']], $this->rows($q));
    }

    #[TestDox('C5. Items of the last order of each user (sibling reference)')]
    public function testC5(): void
    {
        $users = new Table('users');
        $orders = new Table('orders');
        $oi = new Table('order_items');
        $last = (new SelectQuery(limit: 1))
            ->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')))
            ->orderBy($orders->getString('created_at'), desc: true);
        $items = (new SelectQuery())
            ->from($oi, $oi->getInteger('order_id')->equals($orders->getInteger('id')));
        $q = (new SelectQuery())->from($users)->from($items)->from($last)
            ->select(['name' => $users->getString('name'), 'product' => $oi->getInteger('product_id')]);

        self::assertSame([['Ann', '501'], ['Ann', '502'], ['Bob', '601']], $this->rows($q));
    }

    #[TestDox('C7. Users with more than one order (HAVING)')]
    public function testC7(): void
    {
        $orders = new Table('orders');
        $q = (new SelectQuery())->from($orders)->groupBy($orders->getInteger('user_id'));
        $q->where($q->count()->greater(1))
            ->select(['user' => $orders->getInteger('user_id'), 'cnt' => $q->count()]);

        self::assertSame([['1', '3']], $this->rows($q));
    }

    #[TestDox('C8. Orders and payments per user: 3 and 2, not 6 and 6; users without either stay')]
    public function testC8(): void
    {
        $users = new Table('users');
        $orders = new Table('orders');
        $payments = new Table('payments');
        $ordersQ = (new SelectQuery())
            ->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')));
        $paymentsQ = (new SelectQuery())
            ->from($payments, $payments->getInteger('user_id')->equals($users->getInteger('id')));
        $q = (new SelectQuery())->from($users)
            ->from($ordersQ, joinType: JoinType::Correlate)
            ->from($paymentsQ, joinType: JoinType::Correlate)
            ->select([
                'name' => $users->getString('name'),
                'orders' => $ordersQ->count(),
                'payments' => $paymentsQ->count(),
            ]);

        self::assertSame([['Ann', '3', '2'], ['Bob', '1', '0'], ['Cid', '0', '0']], $this->rows($q));
    }

    #[TestDox('C9. A row per order, with the number of orders of its user')]
    public function testC9(): void
    {
        $users = new Table('users');
        $orders = new Table('orders');
        $ordersQ = (new SelectQuery())
            ->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')));
        $q = (new SelectQuery())->from($users)->from($ordersQ)
            ->select([
                'name' => $users->getString('name'),
                'total' => $orders->getNumeric('total'),
                'cnt' => $ordersQ->count(),
            ]);

        self::assertSame([['Ann', '5', '3'], ['Ann', '7', '3'], ['Ann', '9', '3'], ['Bob', '4', '1']], $this->rows($q));
    }

    #[TestDox('C16. Sum and latest date of orders per user; NULL for a user without orders')]
    public function testC16(): void
    {
        $users = new Table('users');
        $orders = new Table('orders');
        $ordersQ = (new SelectQuery())
            ->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')));
        $q = (new SelectQuery())->from($users)->from($ordersQ, joinType: JoinType::Correlate)
            ->select([
                'name' => $users->getString('name'),
                'total' => $ordersQ->sum($orders->getNumeric('total')),
                'last' => $ordersQ->max($orders->getString('created_at')),
            ]);

        self::assertSame([['Ann', '21', '2026-03-01'], ['Bob', '4', '2026-01-15'], ['Cid', null, null]], $this->rows($q));
    }

    #[TestDox('C17. Items per user through their orders: 2, 1, NULL')]
    public function testC17(): void
    {
        $users = new Table('users');
        $orders = new Table('orders');
        $oi = new Table('order_items');
        $itemsQ = (new SelectQuery())
            ->from($oi, $oi->getInteger('order_id')->equals($orders->getInteger('id')));
        $ordersQ = (new SelectQuery())
            ->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')))
            ->from($itemsQ, joinType: JoinType::Correlate);
        $q = (new SelectQuery())->from($users)->from($ordersQ, joinType: JoinType::Correlate)
            ->select(['name' => $users->getString('name'), 'items' => $ordersQ->sum($itemsQ->count())]);

        self::assertSame([['Ann', '2'], ['Bob', '1'], ['Cid', null]], $this->rows($q));
    }

    #[TestDox('C18. A row per order with its item count')]
    public function testC18(): void
    {
        $users = new Table('users');
        $orders = new Table('orders');
        $oi = new Table('order_items');
        $itemsQ = (new SelectQuery())
            ->from($oi, $oi->getInteger('order_id')->equals($orders->getInteger('id')));
        $ordersQ = (new SelectQuery())
            ->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')))
            ->from($itemsQ, joinType: JoinType::Correlate);
        $q = (new SelectQuery())->from($users)->from($ordersQ)
            ->select([
                'name' => $users->getString('name'),
                'total' => $orders->getNumeric('total'),
                'items' => $itemsQ->count(),
            ]);

        self::assertSame([['Ann', '5', '0'], ['Ann', '7', '0'], ['Ann', '9', '2'], ['Bob', '4', '1']], $this->rows($q));
    }

    #[TestDox('C18a. The link of a Correlate query is the same in its where() and in from(), for every shape of it')]
    public function testCorrelateLink(): void
    {
        // Ann: 5, 7, 9; Bob: 4; Cid: none. What the subquery is like => [count, sum, the same with a condition on total besides]
        $shapes = [
            'all' => [[], [['3', '21'], ['1', '4'], ['0', null]], [['2', '16'], ['0', null], ['0', null]]],
            'last one' => [['limit' => 1], [['1', '9'], ['1', '4'], ['0', null]], [['1', '9'], ['0', null], ['0', null]]],
            'last two' => [['limit' => 2], [['2', '16'], ['1', '4'], ['0', null]], [['2', '16'], ['0', null], ['0', null]]],
            'past the last' => [['offset' => 1], [['2', '12'], ['0', null], ['0', null]], [['1', '7'], ['0', null], ['0', null]]],
        ];

        foreach ($shapes as $name => [$options, $all, $some]) {
            foreach ([[false, $all], [true, $some]] as [$more, $expected]) {
                foreach ($options === [] ? ['where', 'from'] : ['where'] as $place) {
                    $users = new Table('users');
                    $orders = new Table('orders');
                    $link = $orders->getInteger('user_id')->equals($users->getInteger('id'));
                    $link = $more ? $link->and($orders->getNumeric('total')->greater(5)) : $link;
                    // its own select list and order are of its rows: they do not get into the way of the aggregates
                    $sub = (new SelectQuery(...$options))->from($orders)->orderBy($orders->getInteger('id'), true)->select(['id' => $orders->getInteger('id')]);
                    $sub = $place === 'where' ? $sub->where($link) : $sub;
                    $q = (new SelectQuery())->from($users)->from($sub, $place === 'from' ? $link : null, JoinType::Correlate)->orderBy($users->getInteger('id'))
                        ->select(['id' => $users->getInteger('id'), 'count' => $sub->count(), 'sum' => $sub->sum($orders->getNumeric('total'))]);
                    self::assertSame(array_map(static fn (int $i, array $row): array => [(string) ($i + 1), ...$row], array_keys($expected), $expected), $this->rows($q), "$name, link in $place" . ($more ? ', more' : ''));
                }
            }
        }
    }

    #[TestDox('C18b. DISTINCT, GROUP BY and a value of a Correlate query linked in from()')]
    public function testCorrelateLinkOutside(): void
    {
        foreach ([
            'distinct' => [
                static fn (Table $o) => (new SelectQuery(distinct: true))->from($o)->select(['user_id' => $o->getInteger('user_id')]),
                static fn (SelectQuery $s, Table $o) => ['n' => $s->count(), 'v' => $o->getInteger('user_id')], [['1', '1'], ['1', '2'], ['0', null]],
            ],
            'grouped' => [
                static fn (Table $o) => (new SelectQuery())->from($o)->groupBy($o->getInteger('user_id')),
                static fn (SelectQuery $s, Table $o) => ['n' => $s->count(), 'm' => $s->max($o->getNumeric('total'))], [['3', '9'], ['1', '4'], ['0', null]],
            ],
            'a value' => [
                static fn (Table $o) => (new SelectQuery())->from($o)->where($o->getNumeric('total')->less(6)),
                static fn (SelectQuery $s, Table $o) => ['v' => $o->getNumeric('total')], [['5'], ['4'], [null]],
            ],
        ] as $name => [$make, $select, $expected]) {
            $users = new Table('users');
            $orders = new Table('orders');
            $sub = $make($orders);
            $q = (new SelectQuery())->from($users)->from($sub, $orders->getInteger('user_id')->equals($users->getInteger('id')), JoinType::Correlate)
                ->orderBy($users->getInteger('id'))->select(['id' => $users->getInteger('id'), ...$select($sub, $orders)]);
            self::assertSame(array_map(static fn (int $i, array $row): array => [(string) ($i + 1), ...$row], array_keys($expected), $expected), $this->rows($q), $name);
        }

        $refused = [
            'counted off' => [new SelectQuery(limit: 2), JoinType::Correlate],
            'not grouped by' => [(new SelectQuery()), JoinType::Correlate],
            'multiplies the rows' => [new SelectQuery(distinct: true), JoinType::Inner],
        ];

        foreach ($refused as $message => [$sub, $type]) {
            $users = new Table('users');
            $orders = new Table('orders');
            $sub->from($orders)->select(['user_id' => $orders->getInteger('user_id')]);
            $sub = $message === 'not grouped by' ? $sub->groupBy($orders->getString('status')) : $sub;

            try {
                $this->rows((new SelectQuery())->from($users)->from($sub, $orders->getInteger('user_id')->equals($users->getInteger('id')), $type)->select(['n' => $sub->count()]));
                self::fail($message);
            } catch (\EugeneErg\Preparer\Exception\PlacementException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    #[TestDox('a AND (b OR c) keeps its parentheses in WHERE, ON, HAVING')]
    public function testOrNextToAnd(): void
    {
        foreach ([
            // without the parentheses the second half would be true for other users too
            'SELECT u.name FROM users u WHERE u.id = 2 AND (u.id = 1 OR u.id > 1)' => [['Bob']],
            'SELECT u.name FROM users u WHERE (u.id = 1 OR u.id > 1) AND u.id = 1' => [['Ann']],
            'SELECT u.name, o.total FROM users u LEFT JOIN orders o ON o.user_id = u.id AND (o.total = 4 OR o.total > 8)' => [['Ann', '9'], ['Bob', '4'], ['Cid', null]],
            'SELECT u.name, o.total FROM users u JOIN orders o ON o.user_id = u.id AND (o.total = 4 OR o.total > 6) WHERE u.id = 1' => [['Ann', '7'], ['Ann', '9']],
            'SELECT o.user_id, COUNT(*) AS n FROM orders o GROUP BY o.user_id HAVING COUNT(*) > 1 AND (MAX(o.total) > 8 OR MIN(o.total) < 5)' => [['1', '3']],
        ] as $sql => $expected) {
            self::assertSame($expected, $this->rows(Sql::select($sql)), $sql);
        }

        $users = new Table('users');
        $id = $users->getInteger('id');
        $q = (new SelectQuery())->from($users)->where($id->equals(2))->where($id->equals(1)->or($id->greater(1)))->select(['name' => $users->getString('name')]);
        self::assertSame([['Bob']], $this->rows($q));
    }

    #[TestDox('(a, b) IN …, (a, b) > …, SELECT *, LIMIT; GROUP BY, HAVING and ORDER BY by the names of the select list')]
    public function testRowsAndNames(): void
    {
        $users = new Table('users', columns: ['id' => Column::integer()->primaryKey(), 'name' => Column::text()]);

        foreach ([
            'SELECT o.id FROM orders o WHERE (o.user_id, o.total) IN ((1, 7), (2, 4), (2, 5)) ORDER BY o.id' => [['11'], ['20']],
            'SELECT o.id FROM orders o WHERE (o.user_id, o.total) NOT IN ((1, 7), (2, 4)) ORDER BY o.id' => [['10'], ['12']],
            // the greatest of each: a computed column of IN (SELECT …) needs no name
            'SELECT o.id FROM orders o WHERE (o.user_id, o.total) IN (SELECT user_id, MAX(total) FROM orders GROUP BY user_id) ORDER BY o.id' => [['12'], ['20']],
            // the next page after the row (1, 11)
            'SELECT o.id FROM orders o WHERE (o.user_id, o.id) > (1, 11) ORDER BY o.user_id, o.id LIMIT 2' => [['12'], ['20']],
            'SELECT o.id FROM orders o WHERE (o.user_id, o.total, o.id) <= (1, 7, 11) ORDER BY o.id' => [['10'], ['11']],
            'SELECT o.id FROM orders o WHERE (o.user_id, o.id) <> (1, 11) ORDER BY o.id LIMIT 2 OFFSET 1' => [['12'], ['20']],
            'WITH t AS (SELECT user_id, SUM(total) AS s FROM orders GROUP BY user_id) SELECT * FROM t ORDER BY s' => [['1', '21'], ['2', '4']],
            "SELECT CASE WHEN o.total > 6 THEN 'much' ELSE 'little' END AS size, COUNT(*) AS n FROM orders o GROUP BY size HAVING n > 1 ORDER BY size DESC" => [['much', '2'], ['little', '2']],
            'SELECT UPPER(u.name) AS name, COUNT(*) AS n FROM users u GROUP BY 1 ORDER BY 1 DESC LIMIT 1' => [['CID', '1']],
            'SELECT DISTINCT o.user_id * 2 AS k FROM orders o ORDER BY k DESC LIMIT 1' => [['4']],
            // the name written is the column's name
            'SELECT x.k FROM (SELECT o.user_id AS k FROM orders o WHERE o.id = 20) x' => [['2']],
        ] as $sql => $expected) {
            self::assertSame($expected, $this->rows(Sql::select($sql)), $sql);
        }

        self::assertSame([['1', 'Ann']], $this->rows(Sql::select("SELECT * FROM {$users} ORDER BY id LIMIT 1")));
        self::assertSame([['1', 'Ann', '3'], ['2', 'Bob', '1'], ['3', 'Cid', '0']], $this->rows(Sql::select("SELECT u.*, o.count() AS n FROM {$users} u CORRELATE orders o ON o.user_id = u.id ORDER BY n DESC, id")));

        $orders = new Table('orders', columns: ['id' => Column::integer(), 'user_id' => Column::integer(), 'total' => Column::integer()]);
        $ids = fn (BooleanType $where): array => array_column($this->rows((new SelectQuery())->from($orders)->where($where)->orderBy($orders->id)->select(['id' => $orders->id])), 0);
        $row = Sql::row($orders->user_id, $orders->total);
        self::assertSame(['11', '20'], $ids($row->in([1, 7], [2, 4])));
        self::assertSame(['12', '20'], $ids($row->greater([1, 7])));
        self::assertSame(['11'], $ids($row->equals([1, 7])));
        self::assertSame([['1', 'Ann']], $this->rows((new SelectQuery(limit: 1))->from($users)->orderBy($users->id)->select($users->all())));
    }

    #[TestDox('A computed column of a subquery is that column outside: NULL where LEFT JOIN finds no row, and through GROUP BY and DISTINCT')]
    public function testComputedColumnsOfSubqueries(): void
    {
        foreach ([
            // Cid has no orders: neither the constant nor COALESCE is counted again outside
            'SELECT u.name, x.has, x.t FROM users u LEFT JOIN (SELECT o.user_id, 1 AS has, COALESCE(o.total, 0) AS t FROM orders o WHERE o.id IN (10, 20)) x ON x.user_id = u.id'
                => [['Ann', '1', '5'], ['Bob', '1', '4'], ['Cid', null, null]],
            'SELECT u.name FROM users u LEFT JOIN (SELECT o.user_id, 1 AS has FROM orders o) x ON x.user_id = u.id WHERE x.has IS NULL' => [['Cid']],
            'SELECT x.k, x.n FROM (SELECT o.total * 2 AS k, COUNT(*) AS n FROM orders o WHERE o.id > 11 GROUP BY k) x' => [['8', '1'], ['18', '1']],
            'SELECT x.k FROM (SELECT DISTINCT o.user_id * 2 AS k FROM orders o) x' => [['2'], ['4']],
            'SELECT u.name, x.d FROM users u JOIN (SELECT o.user_id + 0 AS k, o.total * 2 AS d FROM orders o) x ON x.k = u.id WHERE x.d > 10' => [['Ann', '14'], ['Ann', '18']],
            // of each row: an aggregate has its row always, the last order may be none
            'SELECT u.name, x.s FROM users u CORRELATE (SELECT COALESCE(SUM(o.total), 0) AS s FROM orders o WHERE o.user_id = u.id) x' => [['Ann', '21'], ['Bob', '4'], ['Cid', '0']],
            'SELECT u.name, x.d FROM users u CORRELATE (SELECT COALESCE(o.total, 0) AS d FROM orders o WHERE o.user_id = u.id ORDER BY o.id DESC LIMIT 1) x' => [['Ann', '9'], ['Bob', '4'], ['Cid', null]],
            'SELECT u.name, x.sum(x.d) AS s FROM users u CORRELATE (SELECT o.total * 2 AS d FROM orders o WHERE o.user_id = u.id) x WHERE x.some(x.d > 10)' => [['Ann', '42']],
        ] as $sql => $expected) {
            self::assertSame($expected, $this->rows(Sql::select($sql)), $sql);
        }

        $users = new Table('users');
        $orders = new Table('orders');
        $x = (new SelectQuery())->from($orders)->select(['user_id' => $orders->getInteger('user_id'), 't' => $orders->getNumeric('total')->coalesce(0)]);
        self::assertSame([['Cid', null]], $this->rows((new SelectQuery())->from($users)
            ->from($x, $orders->getInteger('user_id')->equals($users->getInteger('id')), JoinType::Left)
            ->where($x->column('t')->isNull())
            ->select(['name' => $users->getString('name'), 't' => $x->column('t')])));
    }

    #[TestDox('(SELECT …) as a value, CORRELATE (FROM …) asked by the name inside, IS DISTINCT FROM, LIKE … ESCAPE')]
    public function testValuesOfQueries(): void
    {
        foreach ([
            'SELECT u.name, (SELECT MAX(o.total) FROM orders o WHERE o.user_id = u.id) AS m FROM users u' => [['Ann', '9'], ['Bob', '4'], ['Cid', null]],
            // no row is NULL, whatever is selected; COUNT has its row always
            'SELECT u.name, (SELECT COALESCE(o.total, 0) FROM orders o WHERE o.user_id = u.id ORDER BY o.id DESC LIMIT 1) AS last, (SELECT COUNT(*) FROM orders o WHERE o.user_id = u.id) AS n FROM users u'
                => [['Ann', '9', '3'], ['Bob', '4', '1'], ['Cid', null, '0']],
            'SELECT o.id FROM orders o WHERE o.total > (SELECT AVG(total) FROM orders)' => [['11'], ['12']],
            'SELECT u.name, COUNT(*) AS n, (SELECT COUNT(*) FROM users) AS of FROM users u JOIN orders o ON o.user_id = u.id GROUP BY u.name' => [['Ann', '3', '3'], ['Bob', '1', '3']],
            'SELECT u.name, o.max(o.total) AS m FROM users u CORRELATE (FROM orders o WHERE o.user_id = u.id)' => [['Ann', '9'], ['Bob', '4'], ['Cid', null]],
            'SELECT u.name, x.max(x.total) AS m FROM users u CORRELATE (FROM orders o WHERE o.user_id = u.id) x WHERE EXISTS x' => [['Ann', '9'], ['Bob', '4']],
            // without ON: all orders of each, and the users who are in one of them
            'SELECT u.name, o.max(o.total) AS m FROM users u CORRELATE orders o WHERE u.id IN o.user_id' => [['Ann', '9'], ['Bob', '9']],
            // one row there is: its column is one value, in WHERE of the users too
            'SELECT u.name, x.max(x.total) AS m FROM users u CORRELATE (FROM orders o WHERE o.id = 20) x WHERE x.user_id = u.id' => [['Bob', '4']],
            'SELECT u.name FROM users u LEFT JOIN orders o ON o.user_id = u.id WHERE o.total IS DISTINCT FROM 4 AND (o.id = 12 OR o.id IS NULL)' => [['Ann'], ['Cid']],
            'SELECT u.name FROM users u LEFT JOIN orders o ON o.user_id = u.id WHERE o.total IS NOT DISTINCT FROM NULL' => [['Cid']],
            'SELECT o.id FROM orders o WHERE (o.user_id, o.total) IS NOT DISTINCT FROM (1, 7)' => [['11']],
            "SELECT u.name FROM users u WHERE CONCAT(u.name, '%') LIKE 'A__!%' ESCAPE '!'" => [['Ann']],
            "SELECT u.name FROM users u WHERE u.name LIKE 'A__!%' ESCAPE '!'" => [],
        ] as $sql => $expected) {
            self::assertSame($expected, $this->rows(Sql::select($sql)), $sql);
        }

        $users = new Table('users');
        $orders = new Table('orders');
        $most = (new SelectQuery())->from($orders)->where($orders->getInteger('user_id')->equals($users->getInteger('id')));
        $most->select(['m' => $most->max($orders->getNumeric('total'))]);
        self::assertSame([['Ann', '9'], ['Bob', '4'], ['Cid', null]], $this->rows(
            (new SelectQuery())->from($users)->select(['name' => $users->getString('name'), 'm' => $most->value()]),
        ));
        self::assertSame([], $this->rows((new SelectQuery())->from($users)->where($users->getString('name')->like('A__!%', '!'))->select(['name' => $users->getString('name')])));
    }

    #[TestDox('UNION, INTERSECT, EXCEPT as statements and anywhere a query is; ORDER BY and LIMIT of the whole, brackets for a part')]
    public function testUnions(): void
    {
        foreach ([
            'SELECT u.name FROM users u UNION SELECT u.name FROM users u ORDER BY name DESC LIMIT 2' => [['Bob'], ['Cid']],
            // by places, named by the first; what is written there needs no name
            'SELECT u.id AS k, u.name AS v FROM users u WHERE u.id = 1 UNION ALL SELECT o.total * 2, CAST(o.id AS text) FROM orders o WHERE o.id = 20 ORDER BY k' => [['1', 'Ann'], ['8', '20']],
            'SELECT u.id FROM users u INTERSECT SELECT o.user_id FROM orders o' => [['1'], ['2']],
            'SELECT u.id FROM users u EXCEPT SELECT o.user_id FROM orders o' => [['3']],
            '(SELECT o.id FROM orders o ORDER BY o.id DESC LIMIT 1) UNION ALL (SELECT u.id FROM users u ORDER BY u.id LIMIT 1) ORDER BY id' => [['1'], ['20']],
            '(SELECT u.id FROM users u EXCEPT SELECT o.user_id FROM orders o) UNION SELECT u.id + 10 FROM users u WHERE u.id = 1' => [['3'], ['11']],
            // whole rows are compared, also by the columns nobody reads outside
            'SELECT x.user_id FROM (SELECT o.user_id, o.id FROM orders o UNION SELECT o.user_id, o.id FROM orders o) x' => [['1'], ['1'], ['1'], ['2']],
            'SELECT COUNT(*) AS n FROM (SELECT o.user_id, o.id FROM orders o UNION SELECT o.user_id, o.id FROM orders o) x' => [['4']],
            'SELECT o.id FROM orders o WHERE o.user_id IN (SELECT u.id FROM users u WHERE u.id = 2 UNION SELECT 5)' => [['20']],
            'SELECT u.name FROM users u WHERE EXISTS (SELECT 1 FROM orders o WHERE o.user_id = u.id UNION ALL SELECT 1 FROM orders o WHERE o.total = u.id + 1)' => [['Ann'], ['Bob'], ['Cid']],
            'WITH t (k) AS (SELECT u.id FROM users u UNION SELECT o.total FROM orders o) SELECT k FROM t ORDER BY k DESC LIMIT 1' => [['9']],
        ] as $sql => $expected) {
            self::assertSame($expected, $this->rows(Sql::select($sql)), $sql);
        }

        $users = new Table('users');
        $orders = new Table('orders');
        $last = (new SelectQuery(limit: 1))->from($orders)->orderBy($orders->getInteger('id'), desc: true)->select(['id' => $orders->getInteger('id')]);
        $union = new Union(false, (new SelectQuery())->from($users)->select(['id' => $users->getInteger('id')]), $last);
        self::assertSame([['20']], $this->rows((new SelectQuery(limit: 1))->from($union)->select($union->all())->orderBy($union->getInteger('id'), desc: true)));
    }

    #[TestDox('DISTINCT ON (a) … ORDER BY a, b: the first row of each a, whole; the same in both databases')]
    public function testDistinctOn(): void
    {
        foreach ([
            // the dearest order of each user, then the last one
            'SELECT DISTINCT ON (user_id) user_id, id, total FROM orders ORDER BY user_id, total DESC' => [['1', '12', '9'], ['2', '20', '4']],
            'SELECT DISTINCT ON (user_id) id FROM orders ORDER BY user_id, id' => [['10'], ['20']],
            'SELECT DISTINCT ON (o.user_id) u.name, o.id FROM orders o JOIN users u ON u.id = o.user_id WHERE o.total < 9 ORDER BY o.user_id DESC, o.total DESC LIMIT 1 OFFSET 1' => [['Ann', '11']],
            'SELECT x.id FROM (SELECT DISTINCT ON (user_id) id, total FROM orders ORDER BY user_id, total DESC) x ORDER BY x.total DESC LIMIT 1' => [['12']],
            'SELECT COUNT(*) AS n, SUM(x.total) AS s FROM (SELECT DISTINCT ON (user_id) total FROM orders ORDER BY user_id, total DESC) x' => [['2', '13']],
            'SELECT DISTINCT ON (user_id) user_id FROM orders' => [['1'], ['2']],
            'SELECT DISTINCT ON (big) o.total > 6 AS big, o.id FROM orders o WHERE o.user_id = 1 AND o.total > 6 ORDER BY big, o.id DESC' => [['1', '12']],
            // of each user, chosen among the user's own; counted after the choice
            'SELECT u.name, (SELECT DISTINCT ON (o.user_id) o.id FROM orders o WHERE o.user_id = u.id ORDER BY o.user_id, o.total DESC) AS id FROM users u' => [['Ann', '12'], ['Bob', '20'], ['Cid', null]],
            'SELECT u.name, x.count() AS n FROM users u CORRELATE (SELECT DISTINCT ON (o.user_id) o.id FROM orders o WHERE o.user_id = u.id ORDER BY o.user_id, o.id) x' => [['Ann', '1'], ['Bob', '1'], ['Cid', '0']],
            'SELECT u.name, x.total FROM users u JOIN (SELECT DISTINCT ON (user_id) user_id, total FROM orders ORDER BY user_id, id DESC) x ON x.user_id = u.id' => [['Ann', '9'], ['Bob', '4']],
            'SELECT u.name FROM users u WHERE u.id IN (SELECT DISTINCT ON (user_id) user_id FROM orders ORDER BY user_id)' => [['Ann'], ['Bob']],
            'SELECT DISTINCT ON (o.user_id) o.user_id, o.total > 6 AS big, COUNT(*) AS n FROM orders o GROUP BY o.user_id, o.total > 6 ORDER BY o.user_id, n DESC LIMIT 1' => [['1', '1', '2']],
            '(SELECT DISTINCT ON (user_id) id FROM orders ORDER BY user_id, id DESC) UNION ALL SELECT id FROM users WHERE id = 3' => [['3'], ['12'], ['20']],
        ] as $sql => $expected) {
            self::assertSame($expected, $this->rows(Sql::select($sql)), $sql);
        }

        $orders = new Table('orders');
        [$id, $user, $total] = [$orders->getInteger('id'), $orders->getInteger('user_id'), $orders->getNumeric('total')];
        $dearest = (new SelectQuery())->from($orders)->orderBy($user)->orderBy($total, desc: true)->select(['id' => $id])->distinctOn($user);
        self::assertSame([['12'], ['20']], $this->rows($dearest));

        $this->expectExceptionMessage('ORDER BY begins with what DISTINCT ON names');
        $this->rows((new SelectQuery())->from($orders)->orderBy($total)->select(['id' => $id])->distinctOn($user));
    }

    #[TestDox('A fraction next to a whole-number column: compared, counted and chosen as a number, exactly')]
    public function testFractions(): void
    {
        foreach ([
            'SELECT o.id FROM orders o WHERE o.total > 6.5 AND o.id < 100000000000000000000.0' => [['11'], ['12']],
            'SELECT o.id FROM orders o WHERE o.total BETWEEN 3.5 AND 5' => [['10'], ['20']],
            'SELECT o.id FROM orders o WHERE o.total IN (4.0, 7.5)' => [['20']],
            'SELECT o.id FROM orders o WHERE (o.user_id, o.total) > (1, 8.5)' => [['12'], ['20']],
            'SELECT o.id FROM orders o WHERE o.total * 0.1 = 0.7' => [['11']],
            'SELECT o.id FROM orders o WHERE GREATEST(o.id, 9.5) = 20' => [['20']],
            'SELECT o.id FROM orders o WHERE CASE WHEN o.id > 11 THEN o.total ELSE 0.5 END = 0.5' => [['10'], ['11']],
            'SELECT o.id FROM orders o WHERE NULLIF(o.total, 5.5) = 5' => [['10']],
            // the greatest as a number, not as a text: \'9.5\' > \'10\'
            'SELECT o.id FROM orders o ORDER BY COALESCE(o.id, 9.5) DESC LIMIT 1' => [['20']],
            "SELECT CASE WHEN 0.1 + 0.2 = 0.3 THEN 'exact' ELSE 'float' END AS a" => [['exact']],
        ] as $sql => $expected) {
            self::assertSame($expected, $this->rows(Sql::select($sql)), $sql);
        }
    }

    #[TestDox('LISTAGG(DISTINCT …): each value once, in order; with FILTER')]
    public function testListaggDistinct(): void
    {
        foreach ([
            "SELECT LISTAGG(DISTINCT o.user_id, ',') WITHIN GROUP (ORDER BY o.user_id) AS x FROM orders o" => [['1,2']],
            "SELECT LISTAGG(DISTINCT o.user_id, ',') WITHIN GROUP (ORDER BY o.user_id DESC) AS x FROM orders o" => [['2,1']],
            "SELECT LISTAGG(DISTINCT u.name, ', ') WITHIN GROUP (ORDER BY u.name DESC) AS x FROM users u JOIN orders o ON o.user_id = u.id" => [['Bob, Ann']],
            // numbers in the order of numbers, not of texts: 5 before 16
            "SELECT LISTAGG(DISTINCT o.id - o.total, ',') WITHIN GROUP (ORDER BY o.id - o.total) AS x FROM orders o" => [['3,4,5,16']],
            "SELECT LISTAGG(DISTINCT o.id, ',') WITHIN GROUP (ORDER BY o.id) FILTER (WHERE o.id < 12) AS x FROM orders o" => [['10,11']],
            // no value: NULL, as without DISTINCT
            "SELECT LISTAGG(DISTINCT o.id, ',') WITHIN GROUP (ORDER BY o.id) AS x FROM users u LEFT JOIN orders o ON o.user_id = u.id WHERE u.id = 3" => [[null]],
            "SELECT LISTAGG(DISTINCT o.user_id, ',') FILTER (WHERE o.total > 4) AS x FROM orders o" => [['1']],
        ] as $sql => $expected) {
            self::assertSame($expected, $this->rows(Sql::select($sql)), $sql);
        }
    }

    #[TestDox('CORRELATE orders o ON …: the rows of each row — o.count(), EXISTS o, x IN o.col, o.every(…) — in a string and in objects')]
    public function testCorrelateRows(): void
    {
        foreach ([
            // rows of each user; the user without orders stays, with nothing
            'SELECT u.name, o.count() AS n, o.sum(o.total) AS s FROM users u CORRELATE orders o ON o.user_id = u.id' => [['Ann', '3', '21'], ['Bob', '1', '4'], ['Cid', '0', null]],
            // asked twice over: the link is in both
            'SELECT u.name, o.count() AS n FROM users u CORRELATE orders o ON o.user_id = u.id WHERE EXISTS o' => [['Ann', '3'], ['Bob', '1']],
            'SELECT u.name, o.count() AS n FROM users u CORRELATE orders o ON o.user_id = u.id WHERE NOT EXISTS o' => [['Cid', '0']],
            'SELECT u.name FROM users u CORRELATE orders o WHERE u.id IN o.user_id' => [['Ann'], ['Bob']],
            'SELECT u.name FROM users u CORRELATE orders o WHERE u.id NOT IN o.user_id' => [['Cid']],
            'SELECT u.name, o.count() AS n FROM users u CORRELATE orders o ON o.user_id = u.id WHERE 7 IN o.total' => [['Ann', '3']],
            'SELECT u.name, o.max(o.total) AS m FROM users u CORRELATE orders o ON o.user_id = u.id WHERE o.some(o.total > 5)' => [['Ann', '9']],
            'SELECT u.name, o.max(o.total) AS m FROM users u CORRELATE orders o ON o.user_id = u.id WHERE o.every(o.total < 5)' => [['Bob', '4'], ['Cid', null]],
            // the last order of each; the sum of the last two
            'SELECT u.name, o.id AS last, o.total FROM users u CORRELATE (FROM orders o WHERE o.user_id = u.id ORDER BY o.id DESC FETCH FIRST 1 ROW ONLY)' => [['Ann', '12', '9'], ['Bob', '20', '4'], ['Cid', null, null]],
            'SELECT u.name, x.sum(o.total) AS s FROM users u CORRELATE (FROM orders o WHERE o.user_id = u.id ORDER BY o.id DESC FETCH FIRST 2 ROWS ONLY) x WHERE EXISTS x' => [['Ann', '16'], ['Bob', '4']],
            // two of them do not multiply each other
            'SELECT u.name, o.count() AS o, p.count() AS p FROM users u CORRELATE orders o ON o.user_id = u.id CORRELATE payments p ON p.user_id = u.id' => [['Ann', '3', '2'], ['Bob', '1', '0'], ['Cid', '0', '0']],
            // a subquery has no list to write; 1 and * in EXISTS say nothing
            'SELECT u.name, o.total FROM users u JOIN (FROM orders o WHERE o.total > 5) ON o.user_id = u.id' => [['Ann', '7'], ['Ann', '9']],
            'SELECT u.name FROM users u WHERE EXISTS (FROM orders o WHERE o.user_id = u.id AND o.total > 5)' => [['Ann']],
            'SELECT u.name FROM users u WHERE EXISTS (SELECT 1 FROM orders o WHERE o.user_id = u.id)' => [['Ann'], ['Bob']],
            'SELECT u.name FROM users u WHERE NOT EXISTS (SELECT * FROM orders o WHERE o.user_id = u.id)' => [['Cid']],
            // numbers alone are numbers; a recursive query is one source
            'SELECT 1 + 1 AS a, 7 - 2.5 AS b, greatest(9, 10) AS c' => [['2', '4.5', '10']],
            "SELECT CASE WHEN 9 < 10 THEN 'less' ELSE 'more' END AS a" => [['less']],
            'WITH RECURSIVE n (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 3) SELECT i FROM n' => [['1'], ['2'], ['3']],
        ] as $sql => $expected) {
            self::assertSame($expected, $this->rows(Sql::select($sql)), $sql);
        }

        $users = new Table('users');
        $orders = new Table('orders');
        $q = (new SelectQuery())->from($users);
        $rows = $q->correlate($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')));
        $q->where($rows->exists())->where($rows->some($orders->getNumeric('total')->greater(5)))
            ->select(['name' => $users->getString('name'), 'n' => $rows->count(), 's' => $rows->sum($orders->getNumeric('total'))]);
        self::assertSame([['Ann', '3', '21']], $this->rows($q));
    }

    #[TestDox('C19. The boss of each employee through a Correlate table; NULL without one')]
    public function testC19(): void
    {
        $emp = new Table('employees');
        $boss = $emp->copy();
        $q = (new SelectQuery())->from($emp)
            ->from($boss, $boss->getInteger('id')->equals($emp->getInteger('boss_id')), JoinType::Correlate)
            ->select(['name' => $emp->getString('name'), 'boss' => $boss->getString('name')]);

        self::assertSame([['Dev', 'Boss'], ['Boss', null]], $this->rows($q));
    }

    #[TestDox('C19. Several candidates: the database refuses, nothing is guessed')]
    public function testC19MoreThanOneRow(): void
    {
        $users = new Table('users');
        $orders = new Table('orders');
        $q = (new SelectQuery())->from($users)
            ->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')), JoinType::Correlate)
            ->select(['total' => $orders->getNumeric('total')]);

        $this->expectException(\PDOException::class);
        $this->rows($q);
    }

    #[TestDox('String syntax: C8 and C5 written as SQL with objects give the same rows')]
    public function testStringSyntax(): void
    {
        [$users, $orders, $payments, $oi] = [new Table('users'), new Table('orders'), new Table('payments'), new Table('order_items')];
        $ordersQ = Sql::select("SELECT FROM {$orders} WHERE {$orders}.user_id = {$users}.id");
        $paymentsQ = Sql::select("SELECT FROM {$payments} WHERE {$payments}.user_id = {$users}.id");

        self::assertSame([['Ann', '3', '2'], ['Bob', '1', '0'], ['Cid', '0', '0']], $this->rows(Sql::select("
            SELECT {$users}.name, {$ordersQ}.count() AS orders, {$paymentsQ}.count() AS payments
            FROM {$users} CORRELATE {$ordersQ} CORRELATE {$paymentsQ}
        ")));

        [$users, $orders] = [new Table('users'), new Table('orders')];
        self::assertSame([['Ann', '501'], ['Ann', '502'], ['Bob', '601']], $this->rows(Sql::select("
            SELECT {$users}.name, {$oi}.product_id AS product
            FROM {$users}
            JOIN (SELECT FROM {$oi} WHERE {$oi}.order_id = {$orders}.id)
            JOIN (SELECT FROM {$orders} WHERE {$orders}.user_id = {$users}.id ORDER BY {$orders}.created_at DESC FETCH FIRST 1 ROWS ONLY)
        ")));

        self::assertSame([['Ann']], $this->rows(Sql::select(
            'SELECT u.name FROM users u WHERE EXISTS (SELECT FROM orders o WHERE o.user_id = u.id AND o.status = :status) AND u.id < 2',
            ['status' => 'paid'],
        )));
    }

    #[TestDox('Functions: IN, NOT IN (query), LIKE, BETWEEN, CASE, ||, COALESCE, LENGTH, dates')]
    public function testFunctions(): void
    {
        [$users, $payments, $orders] = [new Table('users'), new Table('payments'), new Table('orders')];
        $payers = (new SelectQuery())->from($payments)->select(['user_id' => $payments->getInteger('user_id')]);
        self::assertSame([['Bob']], $this->rows((new SelectQuery())->from($users)
            ->where($users->getInteger('id')->in(1, 2))
            ->where($users->getInteger('id')->in($payers)->not())
            ->select(['name' => $users->getString('name')])));

        self::assertSame([['10'], ['11'], ['12']], $this->rows(Sql::select("
            SELECT {$orders}.id FROM {$orders} JOIN {$users} ON {$users}.id = {$orders}.user_id
            WHERE LOWER({$users}.name) LIKE 'a%'
        ")));

        [$users, $orders] = [new Table('users'), new Table('orders')];
        self::assertSame(
            [['10', 'small', 'Ann!', '3'], ['11', 'big', 'Ann!', '3'], ['12', 'big', 'Ann!', '3'], ['20', 'small', 'Bob!', '3']],
            $this->rows(Sql::select("
                SELECT {$orders}.id, CASE WHEN {$orders}.total > 6 THEN 'big' ELSE 'small' END AS size,
                       {$users}.name || '!' AS who, CHAR_LENGTH({$users}.name) AS len
                FROM {$orders} JOIN {$users} ON {$users}.id = {$orders}.user_id
            ")),
        );

        $orders = new Table('orders');
        self::assertSame([['10'], ['11']], $this->rows(Sql::select("SELECT {$orders}.id FROM {$orders} WHERE {$orders}.total BETWEEN 5 AND 8")));

        $clients = new Table('clients');
        self::assertSame([['none']], $this->rows(Sql::select("SELECT COALESCE(NULL, 'none') AS v FROM {$clients}")));

        $events = new Table('events');
        $at = $events->getDateTime('at');
        self::assertSame([['2026', '3', '15', '30']], $this->rows((new SelectQuery())->from($events)
            ->where($at->less(Sql::now()))
            ->where($at->greaterOrEquals(new \DateTimeImmutable('2026-01-01')))
            ->select(['y' => $at->year(), 'm' => $at->month(), 'd' => $at->day(), 's' => $at->second()])));
    }

    #[TestDox('Connection: values come back with PHP types, the same on every database')]
    public function testConnectionTypes(): void
    {
        $db = new Connection(self::$connections[static::class] ?? throw new \LogicException('No connection.'));
        [$users, $orders, $events] = [new Table('users'), new Table('orders'), new Table('events')];

        $row = $db->fetchOne((new SelectQuery())->from($users)->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')))
            ->where($orders->getInteger('id')->equals(12))
            ->select([
                'id' => $users->getInteger('id'),
                'name' => $users->getString('name'),
                'total' => $orders->getNumeric('total'),
                'paid' => $orders->getString('status')->equals('paid'),
            ]));
        self::assertSame(['id' => 1, 'name' => 'Ann', 'total' => '9', 'paid' => true], $row);

        $at = $db->fetchValue((new SelectQuery())->from($events)->select(['at' => $events->getDateTime('at')]));
        self::assertInstanceOf(\DateTimeImmutable::class, $at);
        self::assertSame('2026-03-15 10:20:30', $at->format('Y-m-d H:i:s'));

        $orders = new Table('orders');
        self::assertSame(4, $db->fetchValue(Sql::select("SELECT COUNT(*) AS n FROM {$orders}")));
    }

    #[TestDox('Connection: a :name left open is bound at execution; the same compiled SQL runs again')]
    public function testConnectionDeferredBind(): void
    {
        $db = new Connection(self::$connections[static::class] ?? throw new \LogicException('No connection.'));
        $users = new Table('users');
        $compiled = $db->compile(Sql::select("SELECT {$users}.id FROM {$users} WHERE {$users}.name = :name"));

        self::assertSame([['id' => 1]], $db->fetchAll($compiled, ['name' => 'Ann']));
        self::assertSame([['id' => 2]], $db->fetchAll($compiled, ['name' => 'Bob']));
    }

    #[TestDox('Connection: "more than one row" is a QueryException with SQLSTATE 21000 and the SQL')]
    public function testConnectionError(): void
    {
        $db = new Connection(self::$connections[static::class] ?? throw new \LogicException('No connection.'));
        [$users, $orders] = [new Table('users'), new Table('orders')];

        try {
            $db->fetchAll(Sql::select("SELECT {$orders}.total FROM {$users} CORRELATE {$orders} ON {$orders}.user_id = {$users}.id"));
            self::fail('Expected a QueryException.');
        } catch (QueryException $e) {
            self::assertSame('21000', $e->sqlState());
            self::assertStringContainsString('SQL: SELECT', $e->getMessage());
            self::assertStringContainsString('is written in its ON', $e->getMessage());
        }
    }

    #[TestDox('Connection: rows as objects through a RowMapper')]
    public function testConnectionMapper(): void
    {
        $pdo = self::$connections[static::class] ?? throw new \LogicException('No connection.');
        $mapper = new class implements RowMapper {
            public function map(array $row, string $class): object
            {
                return new $class(...$row);
            }
        };
        $users = new Table('users');
        $q = Sql::select("SELECT {$users->getInteger('id')} AS id, {$users}.name FROM {$users} WHERE {$users}.id = 2");

        self::assertEquals([new UserRow(2, 'Bob')], (new Connection($pdo, mapper: $mapper))->fetchAll($q, [], UserRow::class));

        $this->expectException(\LogicException::class);
        (new Connection($pdo))->fetchAll($q, [], UserRow::class);
    }

    #[TestDox('C12. Values as a source')]
    public function testC12(): void
    {
        $v = new Values(['id' => 1, 'is_new' => false], ['id' => 2, 'is_new' => true]);
        $q = (new SelectQuery())->from($v)->where($v->getBoolean('is_new'))->select(['id' => $v->getInteger('id')]);

        self::assertSame([['2']], $this->rows($q));
    }

    #[TestDox('A computed column of the query around, read inside a subquery: it is one value there')]
    public function testComputedOutside(): void
    {
        $emp = new Table('employees');
        $other = new Table('employees');
        $q = (new SelectQuery())->from($emp);
        $q->select(['name' => $emp->getString('name'), 'sum' => $emp->getInteger('id')->plus($emp->getInteger('boss_id'))]);
        $sum = $q->column('sum');
        self::assertInstanceOf(NumericType::class, $sum);
        $q->where((new SelectQuery())->from($other)->where($other->getInteger('id')->times(6)->equals($sum->times(2)))->exists());

        // (2 + 1) * 2 = 1 * 6, and not 2 + 1 * 2
        self::assertSame([['Dev', '3']], $this->rows($q));
    }

    #[TestDox('C13–C14. Union: NULL fill and a part column')]
    public function testUnion(): void
    {
        $clients = new Table('clients');
        $partners = new Table('partners');
        $cq = (new SelectQuery())->from($clients)
            ->select(['name' => $clients->getString('name'), 'email' => $clients->getString('email')]);
        $pq = (new SelectQuery())->from($partners)
            ->select(['name' => $partners->getString('name'), 'inn' => $partners->getString('inn')]);
        $u = new Union(false, $cq, $pq);
        $q = (new SelectQuery())->from($u)->select([
            'name' => $u->getString('name'),
            'email' => $u->getString('email'),
            'inn' => $u->part(2)->getString('inn'),
        ]);

        self::assertSame([['Acme', 'a@acme.test', null], ['Bolt', null, '7701']], $this->rows($q));
    }

    #[TestDox('C15. Self-join')]
    public function testC15(): void
    {
        $emp = new Table('employees');
        $boss = $emp->copy();
        $q = (new SelectQuery())->from($emp)
            ->from($boss, $boss->getInteger('id')->equals($emp->getInteger('boss_id')))
            ->select(['name' => $emp->getString('name'), 'boss' => $boss->getString('name')]);

        self::assertSame([['Dev', 'Boss']], $this->rows($q));
    }

    /** @return list<list<string|null>> rows sorted, so the check does not depend on the plan's order */
    private function rows(SelectQuery $query): array
    {
        $compiled = $this->compiler()->compile($query);
        $pdo = self::$connections[static::class] ?? throw new \LogicException('No connection.');
        // PDO only knows "?" placeholders; PostgreSQL ones are $1, $2… in text order, each used once.
        $statement = $pdo->prepare((string) preg_replace('/\$\d+/', '?', $compiled->sql));

        foreach ($compiled->params as $i => $value) {
            $statement->bindValue($i + 1, $value, match (true) {
                is_int($value) => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_BOOL,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            });
        }

        $statement->execute();
        /** @var list<list<mixed>> $fetched */
        $fetched = $statement->fetchAll(PDO::FETCH_NUM);
        $rows = array_map(
            static fn (array $row): array => array_map(
                static fn (mixed $v): ?string => $v === null ? null : (is_scalar($v) ? (string) $v : null),
                $row,
            ),
            $fetched,
        );
        usort($rows, static fn (array $a, array $b): int => strcmp(serialize($a), serialize($b)));

        return $rows;
    }
}
