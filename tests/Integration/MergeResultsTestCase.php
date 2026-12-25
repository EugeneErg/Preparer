<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Enum\Overriding;
use Tests\Connection;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Exception\QueryException;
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

    /**
     * @param list<list<int|string|null>> $users after it
     * @param list<string> $returned
     */
    #[DataProvider('bySource')]
    #[TestDox('What the source has not, and what is returned: $_dataName')]
    public function testBySource(string $sql, array $users, array $returned): void
    {
        foreach ([$sql, "$sql RETURNING u.id, u.name AS now"] as $i => $text) {
            $this->setUp();
            $merge = Sql::statement($text); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)

            if ($this->isOld()) {
                try {
                    $this->db()->execute($merge);
                    self::fail('Not refused.');
                } catch (PlacementException $e) {
                    self::assertSame(PlacementError::FeatureNotSupported, $e->error);
                }

                continue;
            }

            if ($i === 0) {
                self::assertSame(count($returned), $this->db()->execute($merge));
            } else {
                $rows = array_map(static fn (array $row): string => json_encode(array_values($row), JSON_THROW_ON_ERROR), $this->db()->fetchAll($merge));
                sort($rows);
                self::assertSame($returned, $rows);
            }

            self::assertEquals($users, $this->table('SELECT * FROM users ORDER BY id'));
        }
    }

    /** @return iterable<string, array{string, list<list<int|string|null>>, list<string>}> */
    public static function bySource(): iterable
    {
        $from = "MERGE INTO users u USING (VALUES (1, 'A'), (7, 'new')) v (id, name) ON v.id = u.id ";
        yield 'a full list' => [$from . 'WHEN MATCHED THEN UPDATE SET name = v.name WHEN NOT MATCHED THEN INSERT (id, name) VALUES (v.id, v.name) WHEN NOT MATCHED BY SOURCE THEN DELETE', [[1, 'A'], [7, 'new']], ['[1,"A"]', '[2,"b"]', '[3,"c"]', '[7,"new"]']];
        yield 'delete only' => [$from . 'WHEN NOT MATCHED BY SOURCE THEN DELETE', [[1, 'a']], ['[2,"b"]', '[3,"c"]']];
        yield 'update' => [$from . "WHEN NOT MATCHED BY SOURCE THEN UPDATE SET name = u.name || '-' WHEN NOT MATCHED BY TARGET THEN INSERT (id) VALUES (v.id)", [[1, 'a'], [2, 'b-'], [3, 'c-'], [7, 'def']], ['[2,"b-"]', '[3,"c-"]', '[7,"def"]']];
        yield 'several' => [$from . "WHEN NOT MATCHED BY SOURCE AND u.id = 2 THEN DO NOTHING WHEN NOT MATCHED BY SOURCE AND u.name = 'c' THEN UPDATE SET name = 'z' WHEN NOT MATCHED BY SOURCE THEN DELETE WHEN MATCHED THEN DELETE", [[2, 'b'], [3, 'z']], ['[1,"a"]', '[3,"z"]']];
        yield 'unknown is not a pair' => ['MERGE INTO users u USING (VALUES (1, 1), (2, NULL)) v (id, n) ON v.id = u.id AND v.n = 1 WHEN NOT MATCHED BY SOURCE THEN DELETE', [[1, 'a']], ['[2,"b"]', '[3,"c"]']];
        yield 'what the pair is by is changed' => ["MERGE INTO users u USING (VALUES ('a'), ('b')) v (name) ON v.name = u.name WHEN MATCHED THEN UPDATE SET name = 'c' WHEN NOT MATCHED BY SOURCE THEN UPDATE SET name = 'a'", [[1, 'c'], [2, 'c'], [3, 'a']], ['[1,"c"]', '[2,"c"]', '[3,"a"]']];
        yield 'another row by the same key' => ["MERGE INTO users u USING (VALUES (1, 'A'), (2, 'b')) v (id, name) ON v.id = u.id AND v.name = u.name WHEN NOT MATCHED THEN INSERT (id, name) VALUES (v.id, v.name) WHEN NOT MATCHED BY SOURCE THEN DELETE", [[1, 'A'], [2, 'b']], ['[1,"A"]', '[1,"a"]', '[3,"c"]']];
        yield 'a condition with a subquery' => ["MERGE INTO users u USING (VALUES (1), (2)) v (id) ON v.id = u.id WHEN NOT MATCHED BY SOURCE AND EXISTS (FROM orders o WHERE o.id = u.id) THEN UPDATE SET name = 'o'", [[1, 'a'], [2, 'b'], [3, 'o']], ['[3,"o"]']];
        yield 'twice in the source' => ["MERGE INTO users u USING orders o ON o.user_id = u.id WHEN NOT MATCHED BY SOURCE THEN DELETE", [[1, 'a'], [2, 'b']], ['[3,"c"]']];
    }

    #[TestDox('A chain of rows; the same in one MERGE as in its string')]
    public function testChain(): void
    {
        $columns = ['id' => Column::integer()->primaryKey(), 'name' => Column::varchar(20)->nullable()];
        $users = new Table('users', columns: $columns);
        $new = new Values(['id' => 1, 'name' => 'x'], ['id' => 9, 'name' => 'y'], ['id' => 10, 'name' => 'no']);
        $merge = (new Rows())->from($new)->merge($users, $new->getInteger('id')->equals($users->id))
            ->whenMatchedUpdate(['name' => $new->getString('name')])
            ->whenNotMatchedInsert(['id' => $new->getInteger('id'), 'name' => $new->getString('name')]);
        $postgres = new PostgresCompiler(version: '18.0');
        self::assertStringStartsWith('MERGE INTO "users" AS "t1" USING (VALUES ', $postgres->compile($merge)->sql);
        self::assertStringEndsWith(' WHEN NOT MATCHED BY SOURCE THEN DELETE RETURNING old."name" AS "was", "t1"."id" AS "id"', $postgres->compile($merge->whenNotMatchedBySourceDelete()->select(['was' => $users->old()->name, 'id' => $users->id]))->sql);
        self::assertSame(3, $this->db()->execute($merge));

        $merge = (new Rows())->from($new)->where($new->getInteger('id')->less(10))->merge($users, $new->getInteger('id')->equals($users->id))
            ->whenNotMatchedBySourceDelete($users->id->less(10))
            ->whenNotMatchedBySourceNothing();

        if (!$this->isOld()) {
            self::assertSame(2, $this->db()->execute($merge));
            self::assertEquals([[1, 'x'], [9, 'y'], [10, 'no']], $this->table('SELECT * FROM users ORDER BY id'));
        }
    }

    #[TestDox('A row twice in the source is an error by the short way of MySQL too, and nothing is changed')]
    public function testTwice(): void
    {
        foreach (['UPDATE SET name = CAST(o.id AS text)', "UPDATE SET name = 'q'", 'DELETE'] as $do) {
            $merge = "MERGE INTO users u USING orders o ON o.user_id = u.id WHEN MATCHED THEN $do WHEN NOT MATCHED THEN INSERT (id) VALUES (o.id)";

            try {
                $this->db()->execute(Sql::statement($merge));
                self::fail('Not refused.');
            } catch (QueryException $e) {
                self::assertSame('21000', $e->sqlState(), $do . $e->getMessage());
            }

            self::assertEquals([[1, 'a'], [2, 'b'], [3, 'c']], $this->table('SELECT * FROM users ORDER BY id'));
        }
    }

    #[TestDox('Its rows read by the query around it: PostgreSQL; MySQL makes it by several statements and refuses')]
    public function testWithin(): void
    {
        $query = Sql::statement("WITH m AS (MERGE INTO users u USING orders o ON o.id = u.id WHEN MATCHED AND o.id < 3 THEN UPDATE SET name = 'm' RETURNING u.id, o.total) SELECT SUM(m.total) AS total FROM m");

        if ($this->db()->family() === 'mysql' || $this->isOld()) {
            $this->expectException(PlacementException::class);
        }

        self::assertEquals(30, $this->db()->fetchValue($query));
        self::assertEquals([[1, 'm'], [2, 'm'], [3, 'c']], $this->table('SELECT * FROM users ORDER BY id'));
    }

    #[TestDox('A number of ours where the table numbers by itself')]
    public function testOverriding(): void
    {
        $mysql = $this->db()->family() === 'mysql';
        $this->pdo?->exec('DROP TABLE IF EXISTS numbered');
        $this->pdo?->exec('CREATE TABLE numbered (id int ' . ($mysql ? 'AUTO_INCREMENT' : 'GENERATED ALWAYS AS IDENTITY') . ' PRIMARY KEY, name varchar(20))');
        $string = Sql::statement("MERGE INTO numbered n USING users u ON u.id = n.id WHEN NOT MATCHED AND u.id = 3 THEN INSERT (id, name) OVERRIDING SYSTEM VALUE VALUES (u.id, u.name)");
        self::assertSame(1, $this->db()->execute($string));

        $users = new Table('users');
        $numbered = new Table('numbered');
        $merge = static fn (Overriding $whose): MergeQuery => (new Rows())->from($users)->where($users->getInteger('id')->equals(2))
            ->merge($numbered, $users->getInteger('id')->equals($numbered->getInteger('id')))
            ->whenNotMatchedInsert(['id' => $users->getInteger('id'), 'name' => $users->getString('name')], overriding: $whose);
        self::assertSame(1, $this->db()->execute($merge(Overriding::System)));
        self::assertEquals([[2, 'b'], [3, 'c']], $this->table('SELECT * FROM numbered ORDER BY id'));
        $this->pdo?->exec('DELETE FROM numbered');

        if ($mysql) {
            $this->expectException(PlacementException::class);
        }

        $this->db()->execute($merge(Overriding::User));
        self::assertEquals([[1, 'b']], $this->table('SELECT * FROM numbered'));
    }

    private function isOld(): bool
    {
        return $this->db()->family() !== 'mysql' && version_compare((string) ($this->pdo?->getAttribute(PDO::ATTR_SERVER_VERSION) ?? ''), '17', '<');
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
        yield 'by source' => ["MERGE INTO users u USING orders o ON o.user_id = u.id WHEN NOT MATCHED BY SOURCE THEN INSERT (id) VALUES (1)", 'WHEN NOT MATCHED BY SOURCE has the row already'];
        yield 'by source reads the source' => ["MERGE INTO users u USING orders o ON o.user_id = u.id WHEN NOT MATCHED BY SOURCE AND o.id = 1 THEN DELETE", 'No source named "o"'];
        yield 'matched by source' => ["MERGE INTO users u USING orders o ON o.user_id = u.id WHEN MATCHED BY SOURCE THEN DELETE", 'WHEN MATCHED is of both'];
        yield 'update unmatched' => ["MERGE INTO users u USING orders o ON o.user_id = u.id WHEN NOT MATCHED THEN DELETE", 'WHEN NOT MATCHED has no row to change'];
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
