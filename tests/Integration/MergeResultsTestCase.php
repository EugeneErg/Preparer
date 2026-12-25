<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use Tests\Connection;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\MergeQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Sql;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** MERGE (docs/merge.md): PostgreSQL's own and that of Connection in MySQL do the same. */
abstract class MergeResultsTestCase extends TestCase
{
    private ?PDO $pdo = null;

    abstract protected static function connect(): ?PDO;

    /** A clean place for the tables of this test. */
    abstract protected static function prepare(PDO $pdo): void;

    protected function setUp(): void
    {
        $this->pdo = static::connect();

        if ($this->pdo === null) {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        static::prepare($this->pdo);

        foreach ([
            'DROP TABLE IF EXISTS orders',
            'DROP TABLE IF EXISTS users',
            "CREATE TABLE users (id int PRIMARY KEY, name varchar(20) DEFAULT 'def')",
            'CREATE TABLE orders (id int PRIMARY KEY, user_id int, total int)',
            "INSERT INTO users VALUES (1, 'a'), (2, 'b'), (3, 'c')",
            'INSERT INTO orders VALUES (1, 1, 10), (2, 1, 20), (3, 2, 5)',
        ] as $sql) {
            $this->pdo->exec($sql);
        }
    }

    /**
     * @param list<list<int|string|null>> $orders after it
     * @param list<list<int|string|null>> $users
     */
    #[DataProvider('merges')]
    #[TestDox('MERGE: $_dataName')]
    public function testMerge(string $sql, int $count, array $orders, array $users): void
    {
        self::assertSame($count, $this->db()->execute(Sql::statement($sql))); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
        self::assertEquals([$orders, $users], [$this->table('SELECT * FROM orders ORDER BY id'), $this->table('SELECT * FROM users ORDER BY id')]);
        self::assertFalse($this->db()->inTransaction());
    }

    #[DataProvider('refused')]
    #[TestDox('Refused, and nothing is changed: $_dataName')]
    public function testRefused(string $sql, string $message): void
    {
        try {
            $this->db()->execute(Sql::statement($sql)); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
            self::fail('Not refused.');
        } catch (\RuntimeException|\LogicException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }

        self::assertEquals([[1, 'a'], [2, 'b'], [3, 'c']], $this->table('SELECT * FROM users ORDER BY id'));
    }

    #[TestDox('By objects, of a described table; into itself by more rows than one portion')]
    public function testObjects(): void
    {
        $users = new Table('users', columns: ['id' => Column::integer()->primaryKey(), 'name' => Column::varchar(20)->nullable()]);
        $new = new Values(['id' => 1, 'name' => 'x'], ['id' => 9, 'name' => 'y']);
        $merge = (new MergeQuery($users, $new, $new->getInteger('id')->equals($users->id)))
            ->whenMatchedUpdate(['name' => $new->getString('name')], $users->name->equals('a'))
            ->whenMatchedNothing()
            ->whenNotMatchedInsert(['id' => $new->getInteger('id'), 'name' => $new->getString('name')]);
        self::assertSame(2, $this->db()->execute($merge));
        self::assertEquals([[1, 'x'], [2, 'b'], [3, 'c'], [9, 'y']], $this->table('SELECT * FROM users ORDER BY id'));

        $this->db()->execute(new InsertQuery(new Table('orders'), new Values(...array_map(static fn (int $i): array => ['id' => $i, 'total' => $i], range(101, 1700)))));
        $orders = new Table('orders');
        $next = $orders->copy();
        self::assertSame(1601, $this->db()->execute((new MergeQuery($orders, $next, $next->getInteger('id')->equals($orders->getInteger('id')->plus(1))))
            ->whenMatchedUpdate(['total' => $next->getInteger('total')])));
        self::assertEquals([[1100, 1101], [1101, 1102], [1102, 1103], [1700, 1700]], $this->table('SELECT id, total FROM orders WHERE id IN (1100, 1101, 1102, 1700) ORDER BY id'));
    }

    #[TestDox('A source of three rows by chance is three rows; MySQL reads it by several statements and refuses it')]
    public function testSourceByChance(): void
    {
        $columns = ['id' => Column::integer()->primaryKey(), 'name' => Column::varchar(20)->nullable()];
        $users = new Table('users', columns: $columns);
        $new = new Table('new_users', columns: $columns);
        $this->pdo?->exec('DROP TABLE IF EXISTS new_users');
        $this->pdo?->exec('CREATE TABLE new_users (id int PRIMARY KEY, name varchar(20))');
        $this->pdo?->exec("INSERT INTO new_users VALUES (1, 'x'), (2, 'x'), (3, 'x'), (4, 'x'), (5, 'x'), (6, 'x')");
        $merge = static fn (Rows $from, ?\EugeneErg\Preparer\Type\BooleanType $when = null): MergeQuery => (new MergeQuery($users, $from, $new->id->equals($users->id)))
            ->whenMatchedUpdate(['name' => $new->name], $when)
            ->whenNotMatchedInsert(['id' => $new->id, 'name' => $new->name]);
        $chance = [
            $merge((new Rows(limit: 3))->from($new)->orderBy(Sql::random())),
            $merge((new Rows(limit: 3))->from($new)),
            $merge((new Rows())->from($new), Sql::random()->less(0.5)),
        ];

        if ($this->db()->family() === 'mysql') {
            foreach ($chance as $query) {
                try {
                    $this->db()->execute($query);
                    self::fail('Not refused.');
                } catch (PlacementException $e) {
                    self::assertSame(PlacementError::FeatureNotSupported, $e->error);
                }
            }

            // read once it may be any
            $this->db()->execute((new MergeQuery($users, (new Rows(limit: 1))->from($new)->where($new->id->greater(4))->orderBy(Sql::random()), $new->id->equals($users->id)))
                ->whenNotMatchedInsert(['id' => $new->id, 'name' => $new->name]));
            self::assertCount(4, $this->table('SELECT * FROM users'));
        } else {
            self::assertSame(3, $this->db()->execute($chance[0]));
        }

        $this->pdo?->exec('DELETE FROM users WHERE id > 3');
        $this->pdo?->exec("UPDATE users SET name = 'o'");
        self::assertSame(4, $this->db()->execute($merge((new Rows(limit: 4))->from($new)->orderBy($new->id, true))));
        self::assertEquals([[1, 'o'], [2, 'o'], [3, 'x'], [4, 'x'], [5, 'x'], [6, 'x']], $this->table('SELECT * FROM users ORDER BY id'));
    }

    #[TestDox('A key of several columns')]
    public function testKeyOfSeveralColumns(): void
    {
        foreach (['PRIMARY KEY', 'UNIQUE'] as $key) {
            $this->pdo?->exec('DROP TABLE IF EXISTS stock');
            $this->pdo?->exec("CREATE TABLE stock (shop int NOT NULL, code varchar(5) NOT NULL, amount int, $key (shop, code))");
            $this->pdo?->exec("INSERT INTO stock VALUES (1, 'a', 10), (1, 'b', 20), (2, 'a', 30), (2, 'b', 40)");
            self::assertSame(3, $this->db()->execute(Sql::statement("MERGE INTO stock s USING (VALUES (1, 'b', 0), (2, 'a', 5), (3, 'a', 7)) d (shop, code, n) ON d.shop = s.shop AND d.code = s.code
                WHEN MATCHED AND d.n = 0 THEN DELETE WHEN MATCHED THEN UPDATE SET amount = s.amount + d.n WHEN NOT MATCHED THEN INSERT (shop, code, amount) VALUES (d.shop, d.code, d.n)")));
            self::assertEquals([[1, 'a', 10], [2, 'a', 35], [2, 'b', 40], [3, 'a', 7]], $this->table('SELECT * FROM stock ORDER BY shop, code'));
        }

        $this->pdo?->exec('DROP TABLE stock');
    }

    #[TestDox('One statement of it: PostgreSQL from 15, never MySQL')]
    public function testCompiled(): void
    {
        $merge = Sql::statement('MERGE INTO users u USING orders o ON o.id = u.id WHEN MATCHED THEN DELETE');
        self::assertSame('MERGE INTO "users" AS "t1" USING "orders" AS "t2" ON "t2"."id" = "t1"."id" WHEN MATCHED THEN DELETE', (new PostgresCompiler())->compile($merge)->sql);

        foreach (['E15' => new PostgresCompiler(version: '14.0'), 'E19' => new MySqlCompiler()] as $code => $compiler) {
            try {
                $compiler->compile($merge);
                self::fail('Not refused.');
            } catch (\EugeneErg\Preparer\Exception\PlacementException $e) {
                self::assertSame($code, $e->error->value);
            }
        }
    }

    /** @return iterable<string, array{string, int, list<list<int|string|null>>, list<list<int|string|null>>}> */
    public static function merges(): iterable
    {
        yield 'upsert' => ["MERGE INTO users u USING (VALUES (1, 'A', 5), (2, 'gone', 0), (7, 'new', 7)) v (id, name, n) ON v.id = u.id WHEN MATCHED THEN UPDATE SET name = v.name WHEN NOT MATCHED THEN INSERT (id, name) VALUES (v.id, v.name)", 3, [[1, 1, 10], [2, 1, 20], [3, 2, 5]], [[1, 'A'], [2, 'gone'], [3, 'c'], [7, 'new']]];
        yield 'all three' => ["MERGE INTO users u USING (VALUES (1, 'A', 5), (2, 'gone', 0), (7, 'new', 7)) v (id, name, n) ON v.id = u.id WHEN MATCHED AND v.n = 0 THEN DELETE WHEN MATCHED THEN UPDATE SET name = u.name || v.name WHEN NOT MATCHED THEN INSERT (id, name) VALUES (v.id, v.name)", 3, [[1, 1, 10], [2, 1, 20], [3, 2, 5]], [[1, 'aA'], [3, 'c'], [7, 'new']]];
        yield 'nothing first' => ["MERGE INTO users u USING (VALUES (1, 'A', 5), (2, 'gone', 0), (7, 'new', 7)) v (id, name, n) ON v.id = u.id WHEN MATCHED AND v.n = 0 THEN DO NOTHING WHEN MATCHED THEN DELETE WHEN NOT MATCHED AND v.n > 100 THEN INSERT (id, name) VALUES (v.id, v.name)", 1, [[1, 1, 10], [2, 1, 20], [3, 2, 5]], [[2, 'b'], [3, 'c']]];
        yield 'two updates' => ["MERGE INTO orders o USING users u ON u.id = o.user_id WHEN MATCHED AND o.total > 15 THEN UPDATE SET total = 0 WHEN MATCHED THEN UPDATE SET total = o.total + 100, user_id = u.id + 1", 3, [[1, 2, 110], [2, 1, 0], [3, 3, 105]], [[1, 'a'], [2, 'b'], [3, 'c']]];
        yield 'null condition' => ["MERGE INTO orders o USING (VALUES (1, NULL), (2, 1)) v (id, f) ON v.id = o.id WHEN MATCHED AND v.f = 1 THEN DELETE WHEN MATCHED THEN UPDATE SET total = 0", 2, [[1, 1, 0], [3, 2, 5]], [[1, 'a'], [2, 'b'], [3, 'c']]];
        yield 'two inserts' => ["MERGE INTO users u USING (VALUES (7, 'x'), (8, 'y')) v (id, name) ON v.id = u.id WHEN NOT MATCHED AND v.id = 7 THEN INSERT (id, name) VALUES (v.id, 'seven') WHEN NOT MATCHED THEN INSERT (id, name) VALUES (v.id, v.name)", 2, [[1, 1, 10], [2, 1, 20], [3, 2, 5]], [[1, 'a'], [2, 'b'], [3, 'c'], [7, 'seven'], [8, 'y']]];
        yield 'grouped' => ["MERGE INTO users u USING (FROM orders GROUP BY user_id) o ON o.user_id = u.id WHEN MATCHED THEN UPDATE SET name = CAST(o.sum(o.total) AS text) WHEN NOT MATCHED THEN INSERT (id, name) VALUES (o.user_id, 'z')", 2, [[1, 1, 10], [2, 1, 20], [3, 2, 5]], [[1, '30'], [2, '5'], [3, 'c']]];
        yield 'default' => ["MERGE INTO users u USING (VALUES (7), (8)) v (id) ON v.id = u.id WHEN NOT MATCHED THEN INSERT (id, name) VALUES (v.id, DEFAULT)", 2, [[1, 1, 10], [2, 1, 20], [3, 2, 5]], [[1, 'a'], [2, 'b'], [3, 'c'], [7, 'def'], [8, 'def']]];
        yield 'twice but one' => ["MERGE INTO users u USING orders o ON o.user_id = u.id WHEN MATCHED AND o.total = 20 THEN UPDATE SET name = CAST(o.total AS text)", 1, [[1, 1, 10], [2, 1, 20], [3, 2, 5]], [[1, '20'], [2, 'b'], [3, 'c']]];
        yield 'self' => ["MERGE INTO orders o USING orders p ON p.id = o.id + 1 WHEN MATCHED THEN UPDATE SET total = p.total", 2, [[1, 1, 20], [2, 1, 5], [3, 2, 5]], [[1, 'a'], [2, 'b'], [3, 'c']]];
        yield 'delete by' => ["MERGE INTO orders o USING users u ON u.id = o.user_id AND u.name = 'a' WHEN MATCHED THEN DELETE", 2, [[3, 2, 5]], [[1, 'a'], [2, 'b'], [3, 'c']]];
    }

    /** @return iterable<string, array{string, string}> */
    public static function refused(): iterable
    {
        yield 'twice' => ["MERGE INTO users u USING orders o ON o.user_id = u.id WHEN MATCHED THEN UPDATE SET name = 'q'", 'A row is paired with several of USING'];
        yield 'duplicate insert' => ["MERGE INTO users u USING (VALUES (7), (7)) v (id) ON v.id = u.id WHEN NOT MATCHED THEN INSERT (id) VALUES (v.id)", 'uplicate'];
        yield 'unmatched reads target' => ["MERGE INTO users u USING orders o ON o.user_id = u.id WHEN NOT MATCHED THEN INSERT (id, name) VALUES (o.id, u.name)", 'No source named "u"'];
        yield 'unreachable' => ["MERGE INTO users u USING orders o ON o.user_id = u.id WHEN MATCHED THEN DELETE WHEN MATCHED AND o.id = 1 THEN DELETE", 'WHEN MATCHED without a condition takes every such row'];
        yield 'insert matched' => ["MERGE INTO users u USING orders o ON o.user_id = u.id WHEN MATCHED THEN INSERT (id) VALUES (1)", 'WHEN MATCHED has the row already'];
        yield 'by source' => ["MERGE INTO users u USING orders o ON o.user_id = u.id WHEN NOT MATCHED BY SOURCE THEN DELETE", 'WHEN NOT MATCHED BY SOURCE is not supported'];
        yield 'update unmatched' => ["MERGE INTO users u USING orders o ON o.user_id = u.id WHEN NOT MATCHED THEN DELETE", 'WHEN NOT MATCHED has no row to change'];
        yield 'returning' => ["MERGE INTO users u USING orders o ON o.user_id = u.id WHEN MATCHED THEN DELETE RETURNING u.id", 'RETURNING of MERGE is not supported yet'];
    }

    private function db(): Connection
    {
        return new Connection($this->pdo ?? self::fail('No database.'));
    }

    /** @return list<list<mixed>> */
    private function table(string $sql): array
    {
        $statement = ($this->pdo ?? self::fail('No database.'))->query($sql);

        return $statement === false ? [] : array_values($statement->fetchAll(PDO::FETCH_NUM));
    }
}
