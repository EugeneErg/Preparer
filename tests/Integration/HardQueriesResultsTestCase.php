<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Connection;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Series;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Hard queries, those one asks whether a builder can write at all: each in both databases, with the same rows.
 * SELECT is only of the whole query, queries inside stand in FROM and JOIN (docs/syntax.md, §3).
 */
abstract class HardQueriesResultsTestCase extends TestCase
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
            'CREATE TABLE users (id int PRIMARY KEY, name varchar(20))',
            'CREATE TABLE orders (id int PRIMARY KEY, user_id int, total int, at date)',
            "INSERT INTO users VALUES (1, 'a'), (2, 'b'), (3, 'c')",
            "INSERT INTO orders VALUES (1, 1, 10, '2026-01-01'), (2, 1, 20, '2026-01-05'), (3, 2, 5, '2026-02-01'), (4, 9, 7, '2026-02-03'), (6, NULL, NULL, NULL)",
        ] as $sql) {
            $this->pdo->exec($sql);
        }
    }

    /** @param list<list<mixed>> $rows */
    #[DataProvider('selects')]
    #[TestDox('Read: $_dataName')]
    public function testSelect(string $sql, array $rows): void
    {
        // numbers by their value: how many digits a quotient has is the database's
        $read = array_map(static fn (array $row): array => array_map(
            static fn (mixed $v): mixed => is_numeric($v) ? round((float) $v, 6) : $v,
            array_values($row),
        ), $this->db()->fetchAll(Sql::statement($sql))); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
        self::assertEquals($rows, $read);
    }

    #[TestDox('A sample of a table: about so many percent of the rows, by chance')]
    public function testSample(): void
    {
        $db = $this->db();
        $t = new Table('sampled', columns: ['id' => Column::integer()->primaryKey(), 'n' => Column::integer(), 'data' => Column::json(['a' => Column::integer()])]);
        $db->execute(new DropTable([$t], ifExists: true));
        $db->execute(new CreateTable($t));
        $i = Series::numbers(1, 4000);
        $db->execute((new Rows())->from($i)->insert($t, ['id' => $i->value(), 'n' => $i->value()->mod(10), 'data' => Sql::jsonObject(['a' => $i->value()])]));
        $count = static function (Table $of) use ($db): mixed {
            $rows = (new Rows())->from($of);

            return $db->fetchValue($rows->select(['n' => $rows->count()]));
        };

        // 2000 of 4000, the deviation is 32: ten of them never happen
        foreach ([$t->sample(50), $t->sample(50, seed: 3), $t->sample(50.0)] as $sample) {
            self::assertEqualsWithDelta(2000, $count($sample), 320);
        }

        self::assertEquals([0, 4000, 0, 4000], [$count($t->sample(0)), $count($t->sample(100)), $count($t->sample(0, pages: true)), $count($t->sample(100, pages: true))]);

        // the same seed, the same rows; without it others
        $ids = static fn (Table $of): array => array_column($db->fetchAll((new Rows())->from($of)->orderBy($of->id)->select(['id' => $of->id])), 'id');
        self::assertSame($ids($t->sample(5, seed: 7)), $ids($t->sample(5, seed: 7)));
        self::assertNotSame($ids($t->sample(5, seed: 7)), $ids($t->sample(5, seed: 8)));
        self::assertNotSame($ids($t->sample(50)), $ids($t->sample(50)));

        // it is counted once: a row of it goes with all it is joined to
        $some = $t->sample(20);
        $rows = (new Rows())->from($some)->from($t, $t->n->equals($some->n)->and($t->id->lessOrEquals(100)))->groupBy($some->id);
        self::assertEquals([10], array_values(array_unique(array_column($db->fetchAll($rows->select(['n' => $rows->count()])), 'n'))));
        // the same rows read twice, and counted twice
        $first = (new Rows())->from($some);

        foreach ([[$first->reuse(), true], [$first->copy(), false]] as [$second, $same]) {
            $left = (new Rows())->from($first)->from($second, $second->of($some)->id->equals($some->id), JoinType::Left)->where($second->of($some)->id->isNull());
            self::assertSame($same, $db->fetchValue($left->select(['n' => $left->count()->equals(0)])));
        }

        // in strings, by parameters, beside others
        foreach ([
            [2000, 320, Sql::select("SELECT COUNT(*) AS n FROM {$t} s TABLESAMPLE BERNOULLI (50) WHERE s.data.a > 0 AND {$t}.id > 0"), []],
            [4000, 0, Sql::select("SELECT COUNT(*) AS n FROM sampled TABLESAMPLE SYSTEM (:p) REPEATABLE (:seed)", ['p' => 100, 'seed' => 4]), []],
            [2000, 320, Sql::select("SELECT COUNT(*) AS n FROM {$t} o JOIN {$t} s TABLESAMPLE BERNOULLI (:p) REPEATABLE (:seed) ON s.id = o.id"), ['p' => 50, 'seed' => 1]],
        ] as [$expected, $delta, $query, $bind]) {
            self::assertEqualsWithDelta($expected, $db->fetchValue($query, $bind), $delta);
        }

        // the rows of the table that are in it are changed
        $some = $t->sample(50);
        $changed = $db->execute((new Rows())->from($t)->from($some, $some->id->equals($t->id))->update($t, ['n' => 77]));
        self::assertEqualsWithDelta(2000, $changed, 320);
        $all = (new Rows())->from($t)->where($t->n->equals(77));
        self::assertEquals($changed, $db->fetchValue($all->select(['n' => $all->count()])));

        try {
            $db->fetchAll(Sql::select("SELECT id FROM {$t} TABLESAMPLE BERNOULLI (:p)"), ['p' => 150]);
            self::fail();
        } catch (QueryException $e) {
            self::assertMatchesRegularExpression('/between 0 and 100|0 to 100 percent/', $e->getMessage());
        }

        $db->execute(new DropTable([$t]));

        foreach ([
            '0 to 100 percent' => fn () => $t->sample(101),
            'A sample of a sample' => fn () => $t->sample(10)->sample(10),
            'The percent of a sample is a number' => fn () => $t->sample($t->n),
            'A sample is read, not changed' => function () use ($t): void {
                $some = $t->sample(10);
                $some = (new Rows())->from($some)->delete($some);
            },
            'TABLESAMPLE is of a table' => fn () => Sql::select("SELECT x.id FROM (FROM {$t} WHERE id > 1) x TABLESAMPLE BERNOULLI (10)"),
        ] as $message => $do) {
            try {
                $do();
                self::fail($message);
            } catch (\InvalidArgumentException|SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    #[TestDox('One table put twice into a string: each place is a table of its own')]
    public function testTableTwice(): void
    {
        $o = new Table('orders', columns: ['id' => Column::integer()->primaryKey(), 'user_id' => Column::integer()->nullable(), 'total' => Column::integer()->nullable()]);
        $u = new Table('users', columns: ['id' => Column::integer()->primaryKey(), 'name' => Column::varchar(20)->nullable()]);

        foreach ([
            [Sql::select("SELECT a.id, b.id AS other FROM {$o} a JOIN {$o} b ON a.user_id = b.user_id AND a.id < b.id"), [['id' => 1, 'other' => 2]]],
            [Sql::select("SELECT {$o}.id, b.id AS other FROM {$o} JOIN {$o} b ON {$o}.user_id = b.user_id AND {$o}.id < b.id"), [['id' => 1, 'other' => 2]]],
            [Sql::select("SELECT {$o}.id FROM {$o} WHERE NOT EXISTS (FROM {$o} b WHERE b.user_id = {$o}.user_id AND b.id <> {$o}.id) ORDER BY id"), [['id' => 3], ['id' => 4], ['id' => 6]]],
            [Sql::select("SELECT a.id, x.sum(x.total) AS s FROM {$o} a CORRELATE {$o} x ON x.user_id = a.user_id WHERE a.id < 3 ORDER BY a.id"), [['id' => 1, 's' => '30'], ['id' => 2, 's' => '30']]],
            [Sql::select("SELECT id FROM {$u} WHERE id = 1 UNION SELECT id FROM {$u} WHERE id = 3 ORDER BY id"), [['id' => 1], ['id' => 3]]],
            [Sql::select("WITH w AS (FROM {$o} WHERE total > 5) SELECT w.id, o.id AS o FROM w JOIN {$o} o ON o.id = w.id + 1 ORDER BY w.id"), [['id' => 1, 'o' => 2], ['id' => 2, 'o' => 3]]],
        ] as [$query, $rows]) {
            self::assertSame($rows, $this->db()->fetchAll($query));
        }

        $this->db()->execute(Sql::statement("INSERT INTO {$o} (id, total) SELECT id + 10, total FROM {$o} WHERE {$o}.id < 3"));
        $this->db()->execute(Sql::statement("DELETE FROM {$o} WHERE EXISTS (FROM {$o} b WHERE b.id = {$o}.id + 10)"));
        $this->db()->execute(Sql::statement("UPDATE {$o} a JOIN {$o} b ON b.id = a.id + 1 SET total = b.total WHERE a.id > 10"));
        self::assertSame([[3, 5], [4, 7], [6, null], [11, 20], [12, 20]], array_map(array_values(...), $this->db()->fetchAll(Sql::select("SELECT id, total FROM {$o} ORDER BY id"))));

        foreach ([
            'stands here as "a" and "b"' => fn () => Sql::select("SELECT {$o}.id FROM {$o} a JOIN {$o} b ON a.id = b.id"),
            'stands here as "c" and "a"' => fn () => Sql::select("SELECT a.id FROM {$o} a WHERE EXISTS (FROM {$o} c WHERE c.id = {$o}.id)"),
            'name each' => fn () => Sql::select("SELECT {$o}.id FROM {$o} CROSS JOIN {$o}"),
        ] as $message => $do) {
            try {
                $do();
                self::fail($message);
            } catch (SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    /**
     * @param list<list<int|string|null>> $orders after it
     * @param list<list<int|string|null>> $users
     */
    #[DataProvider('changes')]
    #[TestDox('Change: $_dataName')]
    public function testChange(string $sql, array $orders, array $users): void
    {
        $tables = [
            '{U}' => (string) $u = new Table('users', columns: ['id' => Column::integer()->primaryKey(), 'name' => Column::varchar(20)->nullable()]),
            '{O}' => (string) $o = new Table('orders', columns: [
                'id' => Column::integer()->primaryKey(), 'user_id' => Column::integer()->nullable(), 'total' => Column::integer()->nullable(), 'at' => Column::date()->nullable(),
            ]),
        ];
        $this->db()->execute(Sql::statement(strtr($sql, $tables))); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
        self::assertEquals([$orders, $users], [$this->table('SELECT * FROM orders ORDER BY id'), $this->table('SELECT * FROM users ORDER BY id')]);
    }

    /** @return iterable<string, array{string, list<list<mixed>>}> */
    public static function selects(): iterable
    {
        yield 'pivot' => ['SELECT u.name, SUM(CASE WHEN o.total > 6 THEN o.total ELSE 0 END) big, COUNT(*) FILTER (WHERE o.total <= 6) small FROM users u LEFT JOIN orders o ON o.user_id = u.id GROUP BY u.name ORDER BY u.name', [['a', 30, 0], ['b', 0, 1], ['c', 0, 0]]];
        yield 'gaps and islands' => ['SELECT MIN(x.id) a, MAX(x.id) b FROM (FROM orders o) x GROUP BY x.id - x.row_number() OVER (ORDER BY x.id) ORDER BY a', [[1, 4], [6, 6]]];
        yield 'moving range date' => ["SELECT id, SUM(total) OVER (ORDER BY at RANGE BETWEEN INTERVAL '7' DAY PRECEDING AND CURRENT ROW) s FROM orders ORDER BY id", [[1, 10], [2, 30], [3, 5], [4, 12], [6, null]]];
        yield 'frame exclude' => ['SELECT id, SUM(total) OVER (ORDER BY id ROWS BETWEEN 1 PRECEDING AND 1 FOLLOWING EXCLUDE CURRENT ROW) s FROM orders ORDER BY id', [[1, 20], [2, 15], [3, 27], [4, 5], [6, 7]]];
        yield 'frame groups' => ['SELECT id, SUM(total) OVER (ORDER BY user_id GROUPS BETWEEN 1 PRECEDING AND CURRENT ROW) s FROM orders ORDER BY id', [[1, 30], [2, 30], [3, 35], [4, 12], [6, 7]]];
        yield 'lag ignore nulls' => ['SELECT id, LAG(total) IGNORE NULLS OVER (ORDER BY id) s FROM orders ORDER BY id', [[1, null], [2, 10], [3, 20], [4, 5], [6, 7]]];
        yield 'recursive tree path' => ["WITH RECURSIVE t (id, path) AS (SELECT u.id, CAST(u.name AS text) FROM users u WHERE u.id = 1 UNION ALL SELECT u.id, t.path || '/' || u.name FROM users u JOIN t ON u.id = t.id + 1) SELECT id, path FROM t ORDER BY id", [[1, 'a'], [2, 'a/b'], [3, 'a/b/c']]];
        yield 'mod fn' => ['SELECT MOD(id, 2) m FROM orders ORDER BY id', [[1], [0], [1], [0], [0]]];
        yield 'several ctes' => ['WITH a AS (FROM orders GROUP BY user_id) SELECT a.user_id FROM a CORRELATE (FROM a z) b WHERE a.sum(a.total) > b.avg(z.sum(z.total)) ORDER BY a.user_id', [[1]]];
        yield 'nested scalar in case' => ['SELECT u.name, CASE WHEN EXISTS o THEN o.max(o.total) ELSE 0 END m FROM users u CORRELATE orders o ON o.user_id = u.id ORDER BY u.name', [['a', 20], ['b', 5], ['c', 0]]];
        yield 'not in null' => ['SELECT u.id FROM users u CORRELATE orders o WHERE u.id NOT IN o.user_id ORDER BY u.id', [[3]]];
        yield 'subquery in having' => ['SELECT o.user_id FROM orders o CORRELATE orders x GROUP BY o.user_id HAVING SUM(o.total) > x.avg(x.total) ORDER BY o.user_id', [[1]]];
        yield 'subquery in order' => ['SELECT u.name FROM users u CORRELATE orders o ON o.user_id = u.id ORDER BY o.count() DESC, u.name', [['a'], ['b'], ['c']]];
        yield 'union of joins paged' => ["(SELECT u.name n FROM users u JOIN orders o ON o.user_id = u.id) UNION ALL (SELECT 'z' n) ORDER BY n DESC LIMIT 2 OFFSET 1", [['b'], ['a']]];
        yield 'intersect precedence' => ['SELECT id FROM users UNION (SELECT id FROM orders INTERSECT SELECT id FROM users) ORDER BY id', [[1], [2], [3]]];
        yield 'mixed set no brackets' => ['SELECT id FROM users UNION SELECT id FROM orders INTERSECT SELECT id FROM users ORDER BY id', [[1], [2], [3]]];
        yield 'nested join' => ['SELECT u.name, o.id FROM users u LEFT JOIN (orders o JOIN users z ON z.id = o.user_id) ON o.user_id = u.id ORDER BY u.name, o.id', [['a', 1], ['a', 2], ['b', 3], ['c', null]]];
        yield 'self join' => ['SELECT a.id, b.id n FROM orders a JOIN orders b ON b.user_id = a.user_id AND b.id > a.id ORDER BY a.id', [[1, 2]]];
        yield 'non-equi join' => ['SELECT a.id, COUNT(b.id) n FROM orders a LEFT JOIN orders b ON b.total < a.total GROUP BY a.id ORDER BY a.id', [[1, 2], [2, 3], [3, 0], [4, 1], [6, 0]]];
        yield 'derived alias columns' => ['SELECT x.id a FROM (FROM users) x ORDER BY x.id', [[1], [2], [3]]];
        yield 'cte columns' => ['WITH x AS (FROM users) SELECT x.id a FROM x ORDER BY x.id', [[1], [2], [3]]];
        yield 'generate_series' => ['SELECT g.i FROM generate_series(1, 3) AS g (i)', [[1], [2], [3]]];
        yield 'calendar gaps' => ['WITH RECURSIVE d (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM d WHERE i < 4) SELECT d.i, COUNT(o.id) n FROM d LEFT JOIN orders o ON o.user_id = d.i GROUP BY d.i ORDER BY d.i', [[1, 2], [2, 1], [3, 0], [4, 0]]];
        yield 'bool expr in select' => ['SELECT id, total > 6 big FROM orders ORDER BY id', [[1, true], [2, true], [3, false], [4, true], [6, null]]];
        yield 'is true' => ['SELECT id FROM orders WHERE (total > 6) IS TRUE ORDER BY id', [[1], [2], [4]]];
        yield 'is not true' => ['SELECT id FROM orders WHERE (total > 6) IS NOT TRUE ORDER BY id', [[3], [6]]];
        yield 'between symmetric' => ['SELECT id FROM orders WHERE total BETWEEN SYMMETRIC 10 AND 1 ORDER BY id', [[1], [3], [4]]];
        yield 'not between' => ['SELECT id FROM orders WHERE total NOT BETWEEN 1 AND 7 ORDER BY id', [[1], [2]]];
        yield 'not like' => ["SELECT name FROM users WHERE name NOT LIKE 'a%' ORDER BY name", [['b'], ['c']]];
        yield 'overlaps' => ['SELECT id FROM orders WHERE (at, at) OVERLAPS (at, at)', [[1], [2], [3], [4]]];
        yield 'unary minus, precedence' => ['SELECT -id + 2 * (total - 1) v FROM orders ORDER BY id', [[17], [36], [5], [8], [null]]];
        yield 'group by several + rollup part' => ['SELECT user_id, id, SUM(total) s FROM orders GROUP BY user_id, ROLLUP (id) ORDER BY user_id, id', [[1, 1, 10], [1, 2, 20], [1, null, 30], [2, 3, 5], [2, null, 5], [9, 4, 7], [9, null, 7], [null, 6, null], [null, null, null]]];
        yield 'grouping()' => ['SELECT user_id, GROUPING(user_id) g, SUM(total) s FROM orders GROUP BY GROUPING SETS ((user_id), ()) ORDER BY g, user_id', [[1, 0, 30], [2, 0, 5], [9, 0, 7], [null, 0, null], [null, 1, 42]]];
        yield 'corr aggregate' => ['SELECT CORR(id, total) c FROM orders', [[-0.46534]]];
        yield 'json agg' => ['SELECT JSON_ARRAYAGG(id) a FROM orders', [['[1, 2, 3, 4, 6]']]];
        yield 'json object' => ["SELECT JSON_OBJECT('id' VALUE id) a FROM orders", [['{"id": 1}'], ['{"id": 2}'], ['{"id": 3}'], ['{"id": 4}'], ['{"id": 6}']]];
        yield 'json build rows' => ["SELECT u.name, JSON_ARRAYAGG(JSON_OBJECT('id' VALUE o.id)) a FROM users u JOIN orders o ON o.user_id = u.id GROUP BY u.name", [['a', '[{"id": 1}, {"id": 2}]'], ['b', '[{"id": 3}]']]];
        yield 'date literal' => ["SELECT id FROM orders WHERE at >= DATE '2026-01-02' ORDER BY id", [[2], [3], [4]]];
        yield 'interval arith' => ["SELECT id FROM orders WHERE at + INTERVAL '1' DAY > CAST('2026-01-03' AS date) ORDER BY id", [[2], [3], [4]]];
        yield 'cross tab window filter' => ['SELECT id, COUNT(*) FILTER (WHERE total > 6) OVER (ORDER BY id) c FROM orders ORDER BY id', [[1, 1], [2, 2], [3, 2], [4, 3], [6, 3]]];
        yield 'distinct agg window' => ['SELECT DISTINCT user_id, COUNT(*) OVER (PARTITION BY user_id) c FROM orders ORDER BY user_id', [[1, 2], [2, 1], [9, 1], [null, 1]]];
        yield 'for update join of' => ['SELECT o.id FROM orders o JOIN users u ON u.id = o.user_id WHERE o.id = 1 FOR UPDATE OF o NOWAIT', [[1]]];
        yield 'concat/coalesce' => ["SELECT COALESCE(name, '-') || ':' || id v FROM users ORDER BY id", [['a:1'], ['b:2'], ['c:3']]];
    }

    /** @return iterable<string, array{string, list<list<int|string|null>>, list<list<int|string|null>>}> */
    public static function changes(): iterable
    {
        yield 'I select join group' => ['INSERT INTO orders (id, user_id, total) SELECT u.id + 100, u.id, SUM(o.total) FROM users u JOIN orders o ON o.user_id = u.id GROUP BY u.id', [[1, 1, 10, '2026-01-01'], [2, 1, 20, '2026-01-05'], [3, 2, 5, '2026-02-01'], [4, 9, 7, '2026-02-03'], [6, null, null, null], [101, 1, 30, null], [102, 2, 5, null]], [[1, 'a'], [2, 'b'], [3, 'c']]];
        yield 'I cte' => ['INSERT INTO orders (id, user_id, total) SELECT MAX(id) + 1, 1, 1 FROM orders', [[1, 1, 10, '2026-01-01'], [2, 1, 20, '2026-01-05'], [3, 2, 5, '2026-02-01'], [4, 9, 7, '2026-02-03'], [6, null, null, null], [7, 1, 1, null]], [[1, 'a'], [2, 'b'], [3, 'c']]];
        yield 'I upsert where' => ["INSERT INTO {U} (id, name) VALUES (1, 'z'), (8, 'n') ON CONFLICT (id) DO UPDATE SET name = excluded.name WHERE users.name <> 'a'", [[1, 1, 10, '2026-01-01'], [2, 1, 20, '2026-01-05'], [3, 2, 5, '2026-02-01'], [4, 9, 7, '2026-02-03'], [6, null, null, null]], [[1, 'a'], [2, 'b'], [3, 'c'], [8, 'n']]];
        yield 'I upsert expr' => ['INSERT INTO {O} o (id, user_id, total) VALUES (1, 1, 5) ON CONFLICT (id) DO UPDATE SET total = o.total + excluded.total', [[1, 1, 15, '2026-01-01'], [2, 1, 20, '2026-01-05'], [3, 2, 5, '2026-02-01'], [4, 9, 7, '2026-02-03'], [6, null, null, null]], [[1, 'a'], [2, 'b'], [3, 'c']]];
        yield 'I select upsert' => ["INSERT INTO {U} (id, name) SELECT o.id, 'n' FROM orders o ON CONFLICT (id) DO NOTHING", [[1, 1, 10, '2026-01-01'], [2, 1, 20, '2026-01-05'], [3, 2, 5, '2026-02-01'], [4, 9, 7, '2026-02-03'], [6, null, null, null]], [[1, 'a'], [2, 'b'], [3, 'c'], [4, 'n'], [6, 'n']]];
        yield 'I values subquery' => ['INSERT INTO orders (id, user_id, total) SELECT 50, MAX(id), 3 FROM users', [[1, 1, 10, '2026-01-01'], [2, 1, 20, '2026-01-05'], [3, 2, 5, '2026-02-01'], [4, 9, 7, '2026-02-03'], [6, null, null, null], [50, 3, 3, null]], [[1, 'a'], [2, 'b'], [3, 'c']]];
        yield 'I overriding' => ["INSERT INTO users (id, name) OVERRIDING SYSTEM VALUE VALUES (70, 'o')", [[1, 1, 10, '2026-01-01'], [2, 1, 20, '2026-01-05'], [3, 2, 5, '2026-02-01'], [4, 9, 7, '2026-02-03'], [6, null, null, null]], [[1, 'a'], [2, 'b'], [3, 'c'], [70, 'o']]];
        yield 'U join aggregate' => ['UPDATE orders SET total = x.sum(x.total) FROM (FROM orders o GROUP BY o.user_id) x WHERE x.user_id = orders.user_id', [[1, 1, 30, '2026-01-01'], [2, 1, 30, '2026-01-05'], [3, 2, 5, '2026-02-01'], [4, 9, 7, '2026-02-03'], [6, null, null, null]], [[1, 'a'], [2, 'b'], [3, 'c']]];
        yield 'U correlated' => ['UPDATE users SET name = CAST(o.count() AS text) CORRELATE orders o ON o.user_id = users.id', [[1, 1, 10, '2026-01-01'], [2, 1, 20, '2026-01-05'], [3, 2, 5, '2026-02-01'], [4, 9, 7, '2026-02-03'], [6, null, null, null]], [[1, '2'], [2, '1'], [3, '0']]];
        yield 'U case bulk' => ['UPDATE orders SET total = CASE id WHEN 1 THEN 100 WHEN 2 THEN 200 ELSE total END WHERE id IN (1, 2)', [[1, 1, 100, '2026-01-01'], [2, 1, 200, '2026-01-05'], [3, 2, 5, '2026-02-01'], [4, 9, 7, '2026-02-03'], [6, null, null, null]], [[1, 'a'], [2, 'b'], [3, 'c']]];
        yield 'U multi column row' => ['UPDATE orders SET user_id = u.id, total = 7 FROM users u WHERE u.id = 3 AND orders.id = 1', [[1, 3, 7, '2026-01-01'], [2, 1, 20, '2026-01-05'], [3, 2, 5, '2026-02-01'], [4, 9, 7, '2026-02-03'], [6, null, null, null]], [[1, 'a'], [2, 'b'], [3, 'c']]];
        yield 'U cte' => ['WITH t AS (FROM orders WHERE total > 6) UPDATE orders SET total = 0 FROM t WHERE t.id = orders.id', [[1, 1, 0, '2026-01-01'], [2, 1, 0, '2026-01-05'], [3, 2, 5, '2026-02-01'], [4, 9, 0, '2026-02-03'], [6, null, null, null]], [[1, 'a'], [2, 'b'], [3, 'c']]];
        yield 'U self subq' => ['UPDATE orders SET total = orders.total + o.max(o.total) CORRELATE orders o WHERE orders.id = 1', [[1, 1, 30, '2026-01-01'], [2, 1, 20, '2026-01-05'], [3, 2, 5, '2026-02-01'], [4, 9, 7, '2026-02-03'], [6, null, null, null]], [[1, 'a'], [2, 'b'], [3, 'c']]];
        yield 'U left join' => ['UPDATE orders o LEFT JOIN users u ON u.id = o.user_id SET total = 0 WHERE u.id IS NULL', [[1, 1, 10, '2026-01-01'], [2, 1, 20, '2026-01-05'], [3, 2, 5, '2026-02-01'], [4, 9, 0, '2026-02-03'], [6, null, 0, null]], [[1, 'a'], [2, 'b'], [3, 'c']]];
        yield 'U window rank' => ['UPDATE orders SET total = r.row_number() OVER (ORDER BY r.total) FROM (FROM orders o) r WHERE r.id = orders.id', [[1, 1, 3, '2026-01-01'], [2, 1, 4, '2026-01-05'], [3, 2, 1, '2026-02-01'], [4, 9, 2, '2026-02-03'], [6, null, 5, null]], [[1, 'a'], [2, 'b'], [3, 'c']]];
        yield 'D duplicates' => ['DELETE FROM orders USING orders b WHERE b.user_id = orders.user_id AND b.id < orders.id', [[1, 1, 10, '2026-01-01'], [3, 2, 5, '2026-02-01'], [4, 9, 7, '2026-02-03'], [6, null, null, null]], [[1, 'a'], [2, 'b'], [3, 'c']]];
        yield 'D not exists' => ['DELETE FROM orders WHERE NOT EXISTS (FROM users u WHERE u.id = orders.user_id)', [[1, 1, 10, '2026-01-01'], [2, 1, 20, '2026-01-05'], [3, 2, 5, '2026-02-01']], [[1, 'a'], [2, 'b'], [3, 'c']]];
        yield 'D cte window' => ['WITH r AS (FROM orders) DELETE FROM orders USING r WHERE r.id = orders.id AND r.row_number() OVER (PARTITION BY r.user_id ORDER BY r.id) > 1', [[1, 1, 10, '2026-01-01'], [3, 2, 5, '2026-02-01'], [4, 9, 7, '2026-02-03'], [6, null, null, null]], [[1, 'a'], [2, 'b'], [3, 'c']]];
        yield 'D self max' => ['DELETE FROM orders CORRELATE orders o WHERE orders.total < o.avg(o.total)', [[2, 1, 20, '2026-01-05'], [6, null, null, null]], [[1, 'a'], [2, 'b'], [3, 'c']]];
        yield 'D several usings' => ['DELETE FROM orders USING users u, users z WHERE u.id = orders.user_id AND z.id = u.id + 1', [[4, 9, 7, '2026-02-03'], [6, null, null, null]], [[1, 'a'], [2, 'b'], [3, 'c']]];
        yield 'X truncate' => ['TRUNCATE TABLE orders', [], [[1, 'a'], [2, 'b'], [3, 'c']]];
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
