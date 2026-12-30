<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Source\Rows;
use DateTimeImmutable;
use Tests\Connection;
use EugeneErg\Preparer\Query\DeleteQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\Index;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * The queries an application usually makes, written as strings over tables that are not described: the same rows
 * in both databases. The rows are compared sorted, as strings.
 */
abstract class TypicalQueriesResultsTestCase extends TestCase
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
            'CREATE TABLE orders (id int PRIMARY KEY, user_id int, total int)',
            "INSERT INTO users VALUES (1, 'a'), (2, 'b'), (3, 'c')",
            'INSERT INTO orders VALUES (1, 1, 10), (2, 1, 20), (3, 2, 5)',
        ] as $sql) {
            $this->pdo->exec($sql);
        }
    }

    #[TestDox('A list for IN is given when the query is run: of any length, of none, inside another; one value is a list of one')]
    public function testListGivenLater(): void
    {
        $db = $this->db();
        $ids = static fn (array $rows): array => array_column($rows, 'id');
        $in = Sql::statement('SELECT id FROM orders WHERE id IN (:ids) AND total > :min ORDER BY id');
        $notIn = Sql::statement('SELECT id FROM orders WHERE id NOT IN (:ids) ORDER BY id');
        self::assertSame([[1, 2], [], [2], [2]], array_map(static fn (mixed $given): array => $ids($db->fetchAll($in, ['ids' => $given, 'min' => 5])), [[1, 2, 3], [], [2], 2]));
        self::assertSame([[3], [1, 2, 3]], array_map(static fn (array $given): array => $ids($db->fetchAll($notIn, ['ids' => $given])), [[1, 2], []]));

        $orders = new Table('orders', columns: ['id' => Column::integer()->primaryKey(), 'total' => Column::integer()]);
        self::assertSame([1, 3], $ids($db->fetchAll((new Rows())->from($orders)->where($orders->total->in(Sql::param('totals')))->orderBy($orders->id)->select(['id' => $orders->id]), ['totals' => [5, 10]])));

        $inside = Sql::statement('SELECT id FROM orders WHERE CASE WHEN id IN (:first) THEN :one ELSE total END IN (:of) ORDER BY id');
        self::assertSame([1, 2, 3], $ids($db->fetchAll($inside, ['first' => [1, 2], 'one' => 7, 'of' => [5, 7]])));
        self::assertSame([3], $ids($db->fetchAll($inside, ['first' => [], 'one' => 7, 'of' => [5, 7]])));

        self::assertSame(2, $db->execute(Sql::statement('UPDATE orders SET total = 0 WHERE id IN (:ids)'), ['ids' => [1, 3]]));
        self::assertSame([1, 3], $ids($db->fetchAll(Sql::statement('DELETE FROM orders WHERE total IN (:totals) RETURNING id'), ['totals' => [0]])));

        foreach ([[$in, ['ids' => [1, null], 'min' => 1], 'The list :ids has NULL in it'], [$in, ['ids' => [1], 'min' => [1]], 'A list is given for :min, and it is one value there']] as [$query, $bind, $message]) {
            try {
                $db->fetchAll($query, $bind);
                self::fail($message);
            } catch (LogicException $e) {
                self::assertStringStartsWith($message, $e->getMessage());
            }
        }
    }

    #[TestDox('ALTER COLUMN of a table not described: one thing changes, all the rest of the column stays')]
    public function testAlterColumn(): void
    {
        $my = $this->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $this->pdo()->exec($my
            ? "CREATE TABLE items (id int PRIMARY KEY, title varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT 'it''s (x)' COMMENT 'a \\'b\\', NOT NULL', at datetime(3) NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3), note text)"
            : "CREATE TABLE items (id int PRIMARY KEY, title varchar(20) COLLATE \"C\" DEFAULT 'it''s (x)', at timestamp(3) NULL DEFAULT CURRENT_TIMESTAMP(3), note text)");
        $db = $this->db();

        foreach ([
            'ALTER TABLE items ALTER COLUMN title SET NOT NULL, ALTER COLUMN at SET NOT NULL',
            'ALTER TABLE items ALTER COLUMN note SET DEFAULT \'none\'',
            'INSERT INTO items (id) VALUES (1)',
        ] as $sql) {
            $db->execute(Sql::statement($sql));
        }

        self::assertSame([["it's (x)", 'none', 1]], array_map(static fn (array $r): array => [$r['title'], $r['note'], (int) ($r['at'] !== null)], $db->fetchAll(Sql::select('SELECT title, note, at FROM items'))));

        if ($my) {
            $row = $this->pdo()->query('SHOW CREATE TABLE items')->fetch(PDO::FETCH_NUM); // @phpstan-ignore method.nonObject
            self::assertIsArray($row);
            self::assertStringContainsString("`title` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'it''s (x)' COMMENT 'a ''b'', NOT NULL'", (string) $row[1]);
            self::assertStringContainsString('`at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3)', (string) $row[1]);
        }

        // the type's CHECK goes with the type, both ways
        $db->execute(Sql::statement('ALTER TABLE items ALTER COLUMN id SET DATA TYPE tinyint'));
        $this->assertFails(static fn () => $db->execute(Sql::statement('INSERT INTO items (id) VALUES (1000)')));
        $db->execute(Sql::statement('ALTER TABLE items ALTER COLUMN id SET DATA TYPE bigint'));
        $db->execute(Sql::statement('INSERT INTO items (id) VALUES (1000)'));
        $db->execute(Sql::statement('ALTER TABLE items ALTER COLUMN title DROP NOT NULL, ALTER COLUMN title DROP DEFAULT, ALTER COLUMN title SET DEFAULT NULL'));
        $db->execute(Sql::statement('INSERT INTO items (id) VALUES (1001)'));
        self::assertNull($db->fetchAll(Sql::select('SELECT title FROM items WHERE id = 1001'))[0]['title']);

        // a column of an enum, there and back
        $db->execute(Sql::statement("ALTER TABLE items ALTER COLUMN note SET DATA TYPE ENUM('none', 'some')"));
        self::assertSame(\EugeneErg\Preparer\Schema\TypeKind::Enum, $db->schema()->table('items')?->getColumns()['note']->type->kind);
        $db->execute(Sql::statement('ALTER TABLE items ALTER COLUMN note SET DATA TYPE varchar(10)'));
        $db->execute(Sql::statement('INSERT INTO items (id) VALUES (2)'));
        self::assertSame(['none', 'none'], array_column($db->fetchAll(Sql::select('SELECT note FROM items WHERE id < 3')), 'note'));
        $this->pdo()->exec('DROP TABLE items');
    }

    #[TestDox('ALTER TABLE of an array of columns: new, changed as a whole and by one thing, renamed and changed at once, dropped; places in MySQL')]
    public function testAlterByArray(): void
    {
        $my = $this->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $db = $this->db();
        $names = static fn (): array => array_keys($db->schema()->table('users')?->getColumns() ?? []);
        $db->execute(new \EugeneErg\Preparer\Ddl\AlterTable(new Table('users'), [
            'phone' => Column::varchar(20)->nullable(),
            'name' => Column::rename('title')->notNull()->default('none'),
            'fax' => Column::integer()->default(1),
        ]));
        $db->execute(Sql::statement('INSERT INTO users (id) VALUES (7)'));
        self::assertEqualsCanonicalizing(['id', 'title', 'phone', 'fax'], $names());
        self::assertSame([['title' => 'none', 'fax' => 1]], $db->fetchAll(Sql::select('SELECT title, fax FROM users WHERE id = 7')));
        $db->execute(new \EugeneErg\Preparer\Ddl\AlterTable(new Table('users'), [
            'fax' => Column::drop(),
            'title' => Column::varchar(50)->nullable()->change(),
        ]));
        self::assertTrue($db->schema()->table('users')?->getColumns()['title']->nullable);
        $place = new \EugeneErg\Preparer\Ddl\AlterTable(new Table('users'), ['mark' => Column::integer()->nullable()->after('id'), 'phone' => Column::keep()->first()]);

        if ($my) {
            $db->execute($place);
            $db->execute(Sql::statement('ALTER TABLE users ADD COLUMN zero integer NULL FIRST, ADD COLUMN one integer NULL AFTER zero'));
            self::assertSame(['zero', 'one', 'phone', 'id', 'mark', 'title'], $names());
        } else {
            $this->expectException(\EugeneErg\Preparer\Exception\PlacementException::class);
            $db->execute($place);
        }
    }

    #[TestDox('Several elements of one array set in one statement, in UPDATE and in ON CONFLICT')]
    public function testElements(): void
    {
        $db = $this->db();
        $this->pdo()->exec('DROP TABLE IF EXISTS lists');
        $t = new Table('lists', columns: ['id' => Column::integer()->primaryKey(), 'a' => Column::array(Column::integer())]);
        $db->execute(Sql::statement("CREATE TABLE {$t}"));
        $db->execute(Sql::statement("INSERT INTO {$t} (id, a) VALUES (1, ARRAY[1, 2, 3])"));
        $db->execute(Sql::statement("UPDATE {$t} SET a[1] = 10, a[3] = 30"));
        self::assertSame([['a' => [10, 2, 30]]], $db->fetchAll(Sql::select("SELECT a FROM {$t}")));
        $db->execute(Sql::statement("INSERT INTO {$t} (id, a) VALUES (1, ARRAY[0]) ON CONFLICT (id) DO UPDATE SET a[2] = 7, a[1] = 5"));
        self::assertSame([['a' => [5, 7, 30]]], $db->fetchAll(Sql::select("SELECT a FROM {$t}")));
        $this->pdo()->exec('DROP TABLE lists');
    }

    #[TestDox('Renamed and changed at once: one statement in MySQL, the rest of the column kept')]
    public function testRenameAndChange(): void
    {
        $db = $this->db();
        $my = $db->family() === 'mysql';
        $users = new Table('users');

        foreach ([
            new \EugeneErg\Preparer\Ddl\AlterTable($users, ['name' => Column::rename('title')->type(\EugeneErg\Preparer\Schema\ColumnType::varchar(50))->default('none')]),
            new \EugeneErg\Preparer\Ddl\AlterTable($users, ['title' => Column::varchar(60)->nullable()->default('x')->change()->rename('name')]),
            new \EugeneErg\Preparer\Ddl\AlterTable($users, ['name' => Column::rename('level')->withoutDefault()]),
        ] as $i => $alter) {
            // written as a whole, of a table not described: its comment is taken away too, by a statement in PostgreSQL
            self::assertCount($my ? 1 : ($i === 1 ? 3 : 2), $db->compile($alter)->statements());
            self::assertTrue($db->isAtomic($alter));
            $db->execute($alter);
        }

        self::assertSame([null, '1', 'a'], [$db->schema()->table('users')?->getColumns()['level']->default, ...$this->table('users')[0]]);
        $db->execute(Sql::statement('ALTER TABLE users ADD COLUMN age tinyint NOT NULL DEFAULT 2'));
        $db->execute(new \EugeneErg\Preparer\Ddl\AlterTable($users, ['age' => Column::rename('years')->notNull()->default(1)]));
        self::assertSame(['id', 'level', 'years'], array_keys($db->schema()->table('users')?->getColumns() ?? []));
    }

    #[TestDox('Indexes given with a table and with its change: made, replaced, renamed, dropped; in MySQL one statement. One fails — nothing is left, the new column neither')]
    public function testIndexes(): void
    {
        $db = $this->db();
        $my = $db->family() === 'mysql';
        $this->pdo()->exec('DROP TABLE IF EXISTS people');
        $names = static fn (): array => array_map(static fn ($i): string => $i instanceof \EugeneErg\Preparer\Ddl\CreateIndex ? $i->name : '?', $db->schema()->indexes('people'));
        $people = new Table('people', columns: [
            'id' => Column::integer()->primaryKey(),
            'email' => Column::varchar(100),
            'nick' => Column::varchar(20)->nullable(),
            'bio' => Column::text(),
        ], indexes: [
            'email' => Index::on('email', static fn (Table $t) => new \EugeneErg\Preparer\Query\Order($t->getNumeric('id')->expression, true)),
            'lower' => Index::on(static fn (Table $t) => $t->getString('email')->lower())->unique(),
            'ix_old' => Index::on('bio')->fulltext()->exact(),
        ]);
        $create = new \EugeneErg\Preparer\Ddl\CreateTable($people);
        $db->execute($create);
        self::assertTrue($db->isAtomic($create));
        self::assertSame(['ix_old', 'people_email_idx', 'people_lower_idx'], $names());
        $db->execute(Sql::statement("INSERT INTO people (id, email, bio) VALUES (1, 'a', ''), (2, 'b', '')"));

        $alter = new \EugeneErg\Preparer\Ddl\AlterTable($people, [
            'age' => Column::integer()->nullable(),
            'nick' => Column::rename('alias'),
        ], [
            'age' => Index::on('age', 'alias'),
            'email' => Index::on('age')->change(),
            'lower' => Index::rename('mail'),
            'ix_old' => Index::drop()->exact(),
        ]);
        self::assertCount($my ? 1 : 7, $db->compile($alter)->statements());
        $db->execute($alter);
        self::assertSame(['people_age_idx', 'people_email_idx', 'people_mail_idx'], $names());

        // 7 in both rows: no unique index, and then no column
        $failing = Sql::statement('ALTER TABLE people ADD COLUMN level integer NOT NULL DEFAULT 7, ADD UNIQUE INDEX p_level (level), DROP INDEX people_age_idx');
        self::assertTrue($db->isAtomic($failing));
        $this->assertFails(static fn () => $db->execute($failing));
        self::assertSame(['id', 'email', 'alias', 'bio', 'age'], array_keys($db->schema()->table('people')?->getColumns() ?? []));
        self::assertSame(['people_age_idx', 'people_email_idx', 'people_mail_idx'], $names());

        $db->execute(Sql::statement('ALTER TABLE people DROP INDEX people_age_idx, RENAME INDEX people_email_idx TO p_years'));
        self::assertSame(['p_years', 'people_mail_idx'], $names());

        // one from its old name to ours, then all of them with the table
        foreach ([
            ['p_years' => Index::rename('years', exact: true)->exact()],
            ['years' => Index::rename('p_years', exact: true)->exact()],
            ['p_years' => Index::rename('years')->exact()],
        ] as $i => $rename) {
            $db->execute(new \EugeneErg\Preparer\Ddl\AlterTable($people, [], $rename));
            self::assertContains(['years', 'p_years', 'people_years_idx'][$i], $names());
        }

        $described = new Table('people', indexes: ['years' => Index::on('age'), 'mail' => Index::on('email')->unique()]);
        $db->execute(new \EugeneErg\Preparer\Ddl\RenameTable($described, 'persons'));
        $renamed = array_map(static fn ($i): string => $i instanceof \EugeneErg\Preparer\Ddl\CreateIndex ? $i->name : '?', $db->schema()->indexes('persons'));
        self::assertSame(['persons_mail_idx', 'persons_years_idx'], $renamed);
        $this->pdo()->exec('DROP TABLE persons');

        try {
            $db->compile(new \EugeneErg\Preparer\Ddl\CreateTable(new Table('people', columns: ['id' => Column::integer()], indexes: [str_repeat('x', 60) => Index::on('id')])));
            self::fail('Taken.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('longer than 63 bytes', $e->getMessage());
        }

        $db->execute(Sql::statement("CREATE TABLE people (id integer PRIMARY KEY, bio text NOT NULL, INDEX p_id (id DESC), INDEX p_bio USING gin (to_tsvector('simple', bio)))"));
        self::assertSame(['p_bio', 'p_id'], $names());
        $this->pdo()->exec('DROP TABLE people');
    }

    #[TestDox('What may be in a transaction, and what leaves nothing after an error')]
    public function testTransactional(): void
    {
        $db = $this->db();
        $my = $db->family() === 'mysql';
        $orders = new Table('orders');
        $index = static fn (bool $concurrently) => new \EugeneErg\Preparer\Ddl\CreateIndex('orders_total', $orders, [$orders->getNumeric('total')], unique: true, concurrently: $concurrently);
        $truncate = new \EugeneErg\Preparer\Ddl\TruncateTable([$orders, new Table('users')]);
        self::assertSame([true, true], [$db->isTransactional(new DeleteQuery($orders)), $db->isAtomic(new DeleteQuery($orders))]);
        self::assertSame([!$my, true], [$db->isTransactional($index(false)), $db->isAtomic($index(false))]);
        self::assertSame([false, true], [$db->isTransactional($index(true)), $db->isAtomic($index(true))]);
        self::assertSame([!$my, !$my], [$db->isTransactional($truncate), $db->isAtomic($truncate)]);
        self::assertFalse($db->isTransactional(new \EugeneErg\Preparer\Ddl\CreateDatabase('x')));

        // MySQL would commit the deletion: refused before anything is sent
        try {
            $db->transaction(static function (Connection $db) use ($orders, $truncate): void {
                $db->execute(new DeleteQuery($orders));
                $db->execute($truncate);

                throw new \RuntimeException('undo');
            });
        } catch (\LogicException $e) {
            self::assertTrue($my);
            self::assertStringContainsString('commits the open transaction', $e->getMessage());
        } catch (\RuntimeException $e) {
            self::assertFalse($my);
        }

        self::assertCount(3, $this->table('orders'));
        // a unique index of repeated values: nothing is left of it
        $db->execute(Sql::statement('UPDATE orders SET total = 1'));
        $this->assertFails(static fn () => $db->execute($index(true)));
        self::assertSame([[], []], [$db->schema()->indexes('orders'), $db->schema()->brokenIndexes('orders')]);

        // PostgreSQL itself leaves it; so does a lost connection. The next try begins with taking it away
        if (!$my) {
            $this->assertFails(fn () => (new Connection($this->pdo()))->execute(new \EugeneErg\Preparer\Compiler\CompiledQuery('CREATE UNIQUE INDEX CONCURRENTLY orders_total ON orders (total)')));
            self::assertSame(['orders_total'], $db->schema()->brokenIndexes('orders'));
        }

        $db->execute(Sql::statement('UPDATE orders SET total = id'));
        $db->execute($index(true));
        self::assertSame([], $db->schema()->brokenIndexes('orders'));
        // the name is taken by one that serves: it stays
        $this->assertFails(static fn () => $db->execute($index(true)));
        $db->execute(Sql::statement('ALTER TABLE orders DROP INDEX orders_total'));
    }

    #[TestDox('A view WITH CHECK OPTION takes only rows it shows, and is read back so; a table made LIKE another has its keys')]
    public function testCheckOption(): void
    {
        $db = $this->db();
        $this->pdo()->exec('DROP VIEW IF EXISTS rich');
        $db->execute(Sql::statement('CREATE VIEW rich (number, amount) AS SELECT o.id, o.total FROM orders o WHERE o.total > 5 WITH CHECK OPTION'));
        $db->execute(Sql::statement('INSERT INTO rich (number, amount) VALUES (10, 6)'));
        $this->assertFails(static fn () => $db->execute(Sql::statement('INSERT INTO rich (number, amount) VALUES (11, 5)')));
        self::assertSame(\EugeneErg\Preparer\Enum\CheckOption::Cascaded, $db->schema()->view('rich')?->getCheckOption());
        $this->pdo()->exec('DROP VIEW rich');
        $this->pdo()->exec('DROP TABLE IF EXISTS copies');
        $db->execute(Sql::statement('CREATE TABLE copies (LIKE orders INCLUDING ALL)'));
        $db->execute(Sql::statement('INSERT INTO copies (id, total) VALUES (1, 1)'));
        $this->assertFails(static fn () => $db->execute(Sql::statement('INSERT INTO copies (id, total) VALUES (1, 1)')));
        $db->execute(Sql::statement('CREATE INDEX CONCURRENTLY copies_total ON copies (total)'));
        self::assertCount(1, $db->schema()->indexes('copies'));
        $db->execute(Sql::statement('TRUNCATE TABLE copies, orders'));
        self::assertSame([[], []], [$this->table('copies'), $this->table('orders')]);
        $this->pdo()->exec('DROP TABLE copies');
    }

    #[TestDox('CREATE TABLE … AS: names of its own, rows of VALUES and UNION; WITH NO DATA — the columns alone')]
    public function testTableFromQuery(): void
    {
        $db = $this->db();

        foreach ([
            ["CREATE TABLE made (a, b) AS VALUES (1, 'x'), (2, 'y') UNION ALL SELECT id, name FROM users", [['1', 'a'], ['1', 'x'], ['2', 'b'], ['2', 'y'], ['3', 'c']]],
            ['CREATE TABLE made AS SELECT id, name FROM users WITH NO DATA', []],
        ] as [$sql, $rows]) {
            $this->pdo()->exec('DROP TABLE IF EXISTS made');
            $db->execute(Sql::statement($sql));
            self::assertSame($rows, $this->table('made'));
            self::assertSame(\EugeneErg\Preparer\Schema\TypeKind::Integer, array_values($db->schema()->table('made')?->getColumns() ?? [])[0]->type->kind);
        }

        $this->pdo()->exec('DROP TABLE made');
    }

    private function assertFails(\Closure $do): void
    {
        try {
            $do();
        } catch (\EugeneErg\Preparer\Exception\QueryException) {
            $this->addToAssertionCount(1);

            return;
        }

        self::fail('The database took it.');
    }

    private function pdo(): PDO
    {
        return $this->pdo ?? throw new \LogicException('No connection.');
    }

    /** @param list<list<string|null>> $rows */
    #[DataProvider('selects')]
    #[TestDox('Read: $_dataName')]
    public function testSelect(string $sql, array $rows): void
    {
        self::assertSame($rows, self::sorted($this->db()->fetchAll(Sql::statement($sql)))); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
    }

    /** @param list<list<string|null>> $rows of the table after it */
    #[DataProvider('changes')]
    #[TestDox('Change: $_dataName')]
    public function testChange(string $sql, array $rows): void
    {
        $this->db()->execute(Sql::statement($sql)); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
        self::assertSame($rows, $this->table(str_contains($sql, 'INTO users') ? 'users' : 'orders'));
    }

    #[TestDox('What needs the columns of a table: * and an upsert in MySQL')]
    public function testDescribed(): void
    {
        $users = new Table('users', columns: ['id' => Column::integer()->primaryKey(), 'name' => Column::varchar(20)->nullable()]);
        self::assertSame([['1', 'a'], ['2', 'b'], ['3', 'c']], self::sorted($this->db()->fetchAll(Sql::select("SELECT * FROM {$users}"))));
        $this->db()->execute(Sql::insert("INSERT INTO {$users} VALUES (4, 'd')"));
        self::assertSame(['4', 'd'], $this->table('users')[3] ?? null);
        $this->db()->execute(Sql::delete('DELETE FROM users WHERE id = 4'));
        $this->db()->execute(Sql::insert("INSERT INTO {$users} (id, name) VALUES (1, 'z') ON CONFLICT (id) DO UPDATE SET name = excluded.name"));
        self::assertSame([['1', 'z'], ['2', 'b'], ['3', 'c']], $this->table('users'));
    }

    #[TestDox('A name of the list in WHERE and beside it: a column of that name comes first')]
    public function testNamesOfTheList(): void
    {
        $orders = new Table('orders', columns: ['id' => Column::integer()->primaryKey(), 'user_id' => Column::integer(), 'total' => Column::integer()]);

        foreach ([
            [Sql::select("SELECT o.id, o.total * 2 AS d, d + 1 AS e FROM {$orders} o WHERE d > 10 AND e < 41"), [['1', '20', '21']]],
            [Sql::select("SELECT user_id, SUM(total) AS s, s * 2 AS d FROM {$orders} WHERE s > 10 GROUP BY user_id"), [['1', '30', '60']]],
            [Sql::select("SELECT u.name, o.sum(o.total) AS s FROM (VALUES (1, 'a'), (2, 'b')) u (id, name) CORRELATE {$orders} o ON o.user_id = u.id WHERE s > 10"), [['a', '30']]],
            [Sql::select("SELECT -total AS id, id AS n FROM {$orders} WHERE id > 1"), [['-20', '2'], ['-5', '3']]],
            [Sql::select('SELECT 2 AS a, a * 3 AS b'), [['2', '6']]],
        ] as [$query, $rows]) {
            self::assertSame($rows, self::sorted($this->db()->fetchAll($query)));
        }

        $this->expectExceptionMessage('"d" is a name of the select list');
        $this->db()->fetchAll(Sql::select('SELECT total * 2 AS d FROM orders WHERE d > 10'));
    }

    #[TestDox('A portion of a described table: found by its key')]
    public function testPortion(): void
    {
        $orders = new Table('orders', columns: ['id' => Column::integer()->primaryKey(), 'user_id' => Column::integer(), 'total' => Column::integer()]);
        self::assertSame(2, $this->db()->execute((new Rows(limit: 2))->from($orders)->orderBy($orders->total, desc: true)->delete($orders)));
        self::assertSame([['3', '2', '5']], $this->table('orders'));
        self::assertSame(1, $this->db()->execute((new Rows(limit: 5))->from($orders)->where($orders->total->greater(1))->update($orders, ['total' => 1])));
        self::assertSame([['3', '2', '1']], $this->table('orders'));

        // a limit counts rows of the table: of others beside it their rows are asked, or they come by correlate()
        $users = new Table('users');
        $q = (new Rows(limit: 1))->from($orders);
        self::assertSame(1, $this->db()->execute($q->where($q->correlate($users, $users->getInteger('id')->equals($orders->user_id))->exists())->delete($orders)));
        // without a limit the order says nothing: all of them
        self::assertSame(0, $this->db()->execute((new Rows())->from($orders)->orderBy($orders->id)->delete($orders)));
        $this->expectExceptionMessage('its limit counts rows of the join');
        $this->db()->execute((new Rows(limit: 1))->from($orders)->from($users, $users->getInteger('id')->equals($orders->user_id))->delete($orders));
    }

    /** @param list<list<string|null>> $rows */
    #[TestDox('A described table changed by what it holds itself: $_dataName')]
    #[DataProvider('ownChanges')]
    public function testOwnChange(string $change, array $rows): void
    {
        $orders = new Table('orders', columns: ['id' => Column::integer()->primaryKey(), 'user_id' => Column::integer(), 'total' => Column::integer()]);
        $this->db()->execute(Sql::statement(str_replace('{orders}', (string) $orders, $change))); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
        self::assertSame($rows, $this->table('orders'));
    }

    /** @return iterable<string, array{string, list<list<string|null>>}> */
    public static function ownChanges(): iterable
    {
        yield 'duplicates' => ['DELETE FROM {orders} a USING orders b WHERE b.user_id = a.user_id AND b.id < a.id', [['1', '1', '10'], ['3', '2', '5']]];
        yield 'a sum' => ['UPDATE {orders} a SET total = o.sum(o.total) CORRELATE orders o ON o.id <= a.id WHERE a.id > 1', [['1', '1', '10'], ['2', '1', '30'], ['3', '2', '35']]];
        yield 'a portion' => ['UPDATE {orders} a SET total = 0 CORRELATE orders o WHERE a.total < o.max(o.total) ORDER BY a.total DESC LIMIT 1', [['1', '1', '0'], ['2', '1', '20'], ['3', '2', '5']]];
        yield 'two columns changing places' => ['UPDATE {orders} a SET user_id = total, total = user_id WHERE id = 1', [['1', '10', '1'], ['2', '1', '20'], ['3', '2', '5']]];
    }

    #[TestDox('DATE and TIMESTAMP written in the query, of a table that is not described; tables in a schema')]
    public function testWrittenDates(): void
    {
        $this->pdo?->exec('DROP TABLE IF EXISTS days');
        $this->pdo?->exec('CREATE TABLE days (id int PRIMARY KEY, d date, t timestamp(6))');
        $this->pdo?->exec("INSERT INTO days VALUES (1, '2026-01-01', '2026-01-01 10:00:00'), (2, '2026-01-02', '2026-01-02 10:00:00.5'), (3, '2026-02-01', '2026-02-01 00:00:00')");
        $ids = fn (SelectQuery $q): array => array_column(self::sorted($this->db()->fetchAll($q)), 0);

        self::assertSame(['2', '3'], $ids(Sql::select("SELECT id FROM days WHERE d >= DATE '2026-01-02'")));
        self::assertSame(['1'], $ids(Sql::select("SELECT id FROM days WHERE d = DATE '2026-01-31' - INTERVAL '30' DAY")));
        self::assertSame(['1', '2'], $ids(Sql::select("SELECT id FROM days WHERE d BETWEEN DATE '2026-01-01' AND DATE '2026-01-31'")));
        self::assertSame(['2'], $ids(Sql::select("SELECT id FROM days WHERE t = TIMESTAMP '2026-01-02 10:00:00.5'")));
        self::assertEquals(
            [['d' => new DateTimeImmutable('2026-01-02'), 't' => new DateTimeImmutable('2026-01-02 10:20:30')]],
            $this->db()->fetchAll(Sql::select("SELECT DATE '2026-01-02' d, TIMESTAMP '2026-01-02 10:20:30' t")),
        );

        $schema = $this->pdo?->query("SELECT table_schema FROM information_schema.tables WHERE table_name = 'days'") ?: throw new \LogicException('No tables.');
        $schema = $schema->fetchColumn();
        self::assertIsString($schema);
        $this->db()->execute(Sql::statement(sprintf('UPDATE "%s".days SET id = 10 WHERE days.id = 1', $schema))); // @phpstan-ignore preparer.sqlNotLiteral (the name is of the test's own schema)
        self::assertSame(['2', '3', '10'], array_column(self::sorted($this->db()->fetchAll(Sql::statement(sprintf('SELECT CAST(days.id AS text) id FROM "%s".days', $schema)))), 0)); // @phpstan-ignore preparer.sqlNotLiteral (the name is of the test's own schema)
    }

    #[DataProvider('refused')]
    #[TestDox('Refused, with what to write: $_dataName')]
    public function testRefused(string $sql, string $hint): void
    {
        $this->expectException(SyntaxException::class);
        $this->expectExceptionMessage($hint);
        Sql::statement($sql); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
    }

    /** @return iterable<string, array{string, list<list<string|null>>}> */
    public static function selects(): iterable
    {
        yield 'join+group+having' => ['SELECT u.name, COUNT(*) AS n FROM users u JOIN orders o ON o.user_id = u.id GROUP BY u.name HAVING COUNT(*) > 1 ORDER BY n DESC LIMIT 5 OFFSET 0', [['a', '2']]];
        yield 'left join null' => ['SELECT u.name FROM users u LEFT JOIN orders o ON o.user_id = u.id WHERE o.id IS NULL', [['c']]];
        yield 'right join' => ['SELECT u.name, o.id FROM orders o RIGHT JOIN users u ON o.user_id = u.id', [['a', '1'], ['a', '2'], ['b', '3'], ['c', null]]];
        yield 'full join' => ['SELECT u.name, o.id FROM orders o FULL JOIN users u ON o.user_id = u.id', [['a', '1'], ['a', '2'], ['b', '3'], ['c', null]]];
        yield 'join using' => ['SELECT u.name FROM users u JOIN orders o USING (id)', [['a'], ['b'], ['c']]];
        yield 'comma from' => ['SELECT u.name FROM users u, orders o WHERE o.user_id = u.id', [['a'], ['a'], ['b']]];
        yield 'distinct' => ['SELECT DISTINCT user_id FROM orders', [['1'], ['2']]];
        yield 'distinct on' => ['SELECT DISTINCT ON (user_id) id, total FROM orders ORDER BY user_id, total DESC', [['2', '20'], ['3', '5']]];
        yield 'count distinct' => ['SELECT COUNT(DISTINCT user_id) AS c FROM orders', [['2']]];
        yield 'in subquery' => ['SELECT u.name FROM users u CORRELATE orders o WHERE u.id IN o.user_id', [['a'], ['b']]];
        yield 'not exists' => ['SELECT u.name FROM users u WHERE NOT EXISTS (FROM orders o WHERE o.user_id = u.id)', [['c']]];
        yield 'scalar subquery' => ['SELECT u.name, o.max(o.total) AS m FROM users u CORRELATE orders o ON o.user_id = u.id', [['a', '20'], ['b', '5'], ['c', null]]];
        yield 'row in list' => ['SELECT id FROM orders WHERE (user_id, total) IN ((1, 10), (2, 5))', [['1'], ['3']]];
        yield 'row in subq' => ['SELECT o.id FROM orders o CORRELATE orders x ON x.user_id = o.user_id WHERE o.total = x.max(x.total)', [['2'], ['3']]];
        yield 'row compare' => ['SELECT id FROM orders WHERE (user_id, id) > (1, 1)', [['2'], ['3']]];
        yield 'values' => ["VALUES (1, 'x'), (2, 'y')", [['1', 'x'], ['2', 'y']]];
        yield 'numbers of a union' => ['SELECT x.a + 1 AS n FROM (SELECT 10 AS a UNION ALL SELECT 11) x', [['11'], ['12']]];
        yield 'union' => ['SELECT id FROM users UNION SELECT user_id FROM orders', [['1'], ['2'], ['3']]];
        yield 'union all order' => ['SELECT id FROM users UNION ALL SELECT id FROM orders ORDER BY id LIMIT 3', [['1'], ['1'], ['2']]];
        yield 'intersect' => ['SELECT id FROM users INTERSECT SELECT id FROM orders', [['1'], ['2'], ['3']]];
        yield 'except' => ['SELECT id FROM users EXCEPT SELECT user_id FROM orders', [['3']]];
        yield 'union then intersect' => ['SELECT id FROM users UNION SELECT total FROM orders INTERSECT SELECT 20', [['1'], ['2'], ['3'], ['20']]];
        yield 'union all then union' => ['SELECT id FROM users UNION ALL SELECT id FROM orders UNION SELECT 1 UNION ALL SELECT 1', [['1'], ['1'], ['2'], ['3']]];
        yield 'from union' => ['SELECT x.id FROM (SELECT id FROM users UNION ALL SELECT id FROM orders) x', [['1'], ['1'], ['2'], ['2'], ['3'], ['3']]];
        yield 'cte' => ['WITH t AS (FROM orders GROUP BY user_id) SELECT u.name, t.sum(t.total) AS s FROM users u JOIN t ON t.user_id = u.id', [['a', '30'], ['b', '5']]];
        yield 'recursive' => ['WITH RECURSIVE n (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 3) SELECT i FROM n', [['1'], ['2'], ['3']]];
        yield 'window' => ['SELECT id, ROW_NUMBER() OVER (PARTITION BY user_id ORDER BY total DESC) AS r, SUM(total) OVER (PARTITION BY user_id) AS s FROM orders', [['1', '2', '30'], ['2', '1', '30'], ['3', '1', '5']]];
        yield 'filter' => ['SELECT COUNT(*) FILTER (WHERE total > 5) AS c FROM orders', [['2']]];
        yield 'window with a filter' => ['SELECT id, COUNT(*) FILTER (WHERE total > 6) OVER (ORDER BY id) c, SUM(total) FILTER (WHERE id > 1) OVER (PARTITION BY user_id) s FROM orders', [['1', '1', '20'], ['2', '2', '20'], ['3', '2', '5']]];
        yield 'window of groups with a filter' => ['SELECT user_id, SUM(COUNT(*)) FILTER (WHERE COUNT(*) > 1) OVER () c FROM orders GROUP BY user_id', [['1', '2'], ['2', '2']]];
        yield 'case' => ["SELECT CASE WHEN total > 5 THEN 'a' ELSE 'b' END AS k FROM orders", [['a'], ['a'], ['b']]];
        yield 'simple case' => ["SELECT CASE user_id WHEN 1 THEN 'a' ELSE 'b' END AS k FROM orders", [['a'], ['a'], ['b']]];
        yield 'order by ordinal' => ['SELECT name FROM users ORDER BY 1', [['a'], ['b'], ['c']]];
        yield 'group ordinal' => ['SELECT name, COUNT(*) AS c FROM users GROUP BY 1', [['a', '1'], ['b', '1'], ['c', '1']]];
        yield 'group by alias' => ['SELECT LOWER(name) AS l, COUNT(*) AS c FROM users GROUP BY l', [['a', '1'], ['b', '1'], ['c', '1']]];
        yield 'fetch first' => ['SELECT id FROM orders ORDER BY id FETCH FIRST 2 ROWS ONLY', [['1'], ['2']]];
        yield 'no from' => ['SELECT 1 + 1 AS x', [['2']]];
        yield 'is true' => ['SELECT id, (total > 6) IS TRUE a, (total > 6) IS NOT FALSE b FROM orders WHERE (total > 100) IS NOT TRUE', [['1', '1', '1'], ['2', '1', '1'], ['3', '', '']]];
        yield 'between symmetric' => ['SELECT id FROM orders WHERE total BETWEEN SYMMETRIC 10 AND 1', [['1'], ['3']]];
        yield 'series' => ['SELECT g.i FROM GENERATE_SERIES(1, 7, 3) AS g (i)', [['1'], ['4'], ['7']]];
        yield 'series back, over nothing' => ['SELECT a, b.b FROM GENERATE_SERIES(3, 1, -2) a LEFT JOIN GENERATE_SERIES(1, NULL) b ON TRUE', [['1', null], ['3', null]]];
        yield 'series of each row' => ['SELECT o.id, g.g FROM orders o JOIN GENERATE_SERIES(1, o.user_id) g', [['1', '1'], ['2', '1'], ['3', '1'], ['3', '2']]];
        yield 'days without orders' => ["SELECT EXTRACT(DAY FROM d.day) n, COUNT(o.id) c FROM GENERATE_SERIES(DATE '2026-01-04', DATE '2026-01-06', INTERVAL '1' DAY) d (day) LEFT JOIN orders o ON o.total = EXTRACT(DAY FROM d.day) GROUP BY d.day", [['4', '0'], ['5', '1'], ['6', '0']]];
        yield 'long series' => ['SELECT COUNT(*) n, MAX(g) m FROM GENERATE_SERIES(1, 50000) g', [['50000', '50000']]];
        yield 'overlaps' => ["SELECT (DATE '2026-01-05', DATE '2026-01-01') OVERLAPS (DATE '2026-01-04', INTERVAL '5' DAY) a, (DATE '2026-01-01', DATE '2026-01-03') OVERLAPS (DATE '2026-01-03', DATE '2026-01-04') b", [['1', '']]];
        yield 'columns named by places' => ['SELECT x.who, x.n FROM (SELECT user_id, COUNT(*) FROM orders GROUP BY user_id UNION SELECT 7, 0) x (who, n)', [['1', '2'], ['2', '1'], ['7', '0']]];
        yield 'joined first' => ["SELECT u.name, o.id FROM users u LEFT JOIN (orders o JOIN users z ON z.id = o.user_id AND z.name = 'a') ON o.user_id = u.id", [['a', '1'], ['a', '2'], ['b', null], ['c', null]]];
        yield 'rollup beside a value' => ['SELECT user_id, id, SUM(total) s FROM orders GROUP BY user_id, ROLLUP (id)', [['1', null, '30'], ['1', '1', '10'], ['1', '2', '20'], ['2', null, '5'], ['2', '3', '5']]];
        yield 'rollups multiplied' => ['SELECT user_id, total, COUNT(*) n FROM orders WHERE id < 3 GROUP BY ROLLUP (user_id), CUBE (total)', [[null, null, '2'], [null, '10', '1'], [null, '20', '1'], ['1', null, '2'], ['1', '10', '1'], ['1', '20', '1']]];
        yield 'rollup by a list' => ['SELECT user_id, id, COUNT(*) n FROM orders GROUP BY ROLLUP ((user_id, id))', [[null, null, '3'], ['1', '1', '1'], ['1', '2', '1'], ['2', '3', '1']]];
        yield 'rollup of an expression' => ['SELECT user_id + 1 u, COUNT(*) n FROM orders GROUP BY ROLLUP (user_id + 1)', [[null, '3'], ['2', '2'], ['3', '1']]];
        yield 'first of each by a window' => ['SELECT x.id FROM (FROM orders o) x WHERE x.row_number() OVER (PARTITION BY x.user_id ORDER BY x.total DESC) = 1', [['2'], ['3']]];
        yield 'groups by a window' => ['SELECT x.user_id FROM (FROM orders o GROUP BY o.user_id) x WHERE x.rank() OVER (ORDER BY x.sum(x.total) DESC) = 1', [['1']]];
        yield 'union all without lists' => ['SELECT x.id, x.name FROM (FROM users UNION ALL FROM users u WHERE u.id > 2) x WHERE x.id > 1', [['2', 'b'], ['3', 'c'], ['3', 'c']]];
        yield 'with without a list, twice' => ['WITH x AS (FROM orders WHERE total > 5) SELECT a.id, b.id AS next FROM x a JOIN x b ON b.id > a.id', [['1', '2']]];
        yield 'a condition on a limited query attached' => ['SELECT u.id, x.count() n FROM users u CORRELATE (FROM orders o ORDER BY o.id DESC LIMIT 2) x ON x.user_id = u.id', [['1', '1'], ['2', '1'], ['3', '0']]];
        yield 'of two tables, twice' => ['WITH x AS (FROM orders o JOIN users u ON u.id = o.user_id) SELECT a.o.id, b.u.name FROM x a JOIN x b ON b.o.id = a.o.id + 1', [['1', 'a'], ['2', 'b']]];
        yield 'attached inside, twice' => ['WITH x AS (FROM users u CORRELATE orders o ON o.user_id = u.id) SELECT a.u.id, b.o.count() n FROM x a JOIN x b ON b.u.id = a.u.id WHERE a.o.count() < 2', [['2', '1'], ['3', '0']]];
        yield 'one of those inside' => ['SELECT u.id FROM users u JOIN (FROM users z CORRELATE orders o ON o.user_id = z.id) x ON x.z.id = u.id WHERE u.id IN x.o.user_id', [['1'], ['2']]];
        yield 'attached beside groups' => ['SELECT u.name, SUM(o.total) s, x.count() n, z.max(z.total) m FROM users u JOIN orders o ON o.user_id = u.id CORRELATE users x CORRELATE orders z ON z.user_id = u.id GROUP BY u.name, u.id', [['a', '30', '3', '20'], ['b', '5', '3', '5']]];
        yield 'attached and grouped by' => ['SELECT x.count() c, COUNT(*) n FROM users u CORRELATE orders x ON x.user_id = u.id GROUP BY x.count()', [['0', '1'], ['1', '1'], ['2', '1']]];
        yield 'attached inside an aggregate' => ['SELECT SUM(o.total * x.count()) s, x.count() n FROM orders o CORRELATE users x', [['105', '3']]];
        yield 'texts and different ones of each' => ["SELECT u.id, o.listagg(CAST(o.total AS text), ', ') WITHIN GROUP (ORDER BY o.total DESC) a, o.count(DISTINCT o.user_id) b, o.sum(o.total) FILTER (WHERE o.total > 10) c FROM users u CORRELATE orders o ON o.user_id = u.id", [['1', '20, 10', '1', '20'], ['2', '5', '1', null], ['3', null, '0', null]]];
        yield 'a costly value of groups, once' => ["SELECT x.name, TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') r, TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') || '!' l FROM (FROM users GROUP BY name) x", [['a', 'z', 'z!'], ['b', 'z', 'z!'], ['c', 'c', 'c!']]];
        yield 'a costly value multiplied' => ["SELECT TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') r, o.id FROM (FROM users GROUP BY id, name) x LEFT JOIN orders o ON o.user_id = x.id", [['c', null], ['z', '1'], ['z', '2'], ['z', '3']]];
        yield 'like escape' => ["SELECT name FROM users WHERE name LIKE 'a!%' ESCAPE '!'", []];
        yield 'between' => ['SELECT id FROM orders WHERE total BETWEEN 1 AND 10', [['1'], ['3']]];
        yield 'is distinct' => ['SELECT id FROM orders WHERE total IS DISTINCT FROM 5', [['1'], ['2']]];
        yield 'grouping sets' => ['SELECT user_id, SUM(total) AS s FROM orders GROUP BY ROLLUP (user_id)', [[null, '35'], ['1', '30'], ['2', '5']]];
        yield 'for update' => ['SELECT id FROM orders WHERE id = 1 FOR UPDATE SKIP LOCKED', [['1']]];
        yield 'any row of a subquery' => ['SELECT u.name FROM users u WHERE (FROM orders o).some(o.user_id = u.id)', [['a'], ['b']]];
        yield 'the last order of each user' => ['SELECT u.name, x.total FROM users u JOIN (FROM orders o WHERE o.user_id = u.id ORDER BY o.total DESC LIMIT 1) x', [['a', '20'], ['b', '5']]];
        yield 'correlate' => ['SELECT u.name, o.count() n, o.sum(o.total) s FROM users u CORRELATE orders o ON o.user_id = u.id', [['a', '2', '30'], ['b', '1', '5'], ['c', '0', null]]];
    }

    /** @return iterable<string, array{string, list<list<string|null>>}> */
    public static function changes(): iterable
    {
        yield 'insert select' => ['INSERT INTO users (id, name) SELECT id + 100, name FROM users', [['1', 'a'], ['2', 'b'], ['3', 'c'], ['101', 'a'], ['102', 'b'], ['103', 'c']]];
        yield 'insert select union' => ["INSERT INTO users (id, name) SELECT 10, 'x' UNION ALL SELECT 11, 'y'", [['1', 'a'], ['2', 'b'], ['3', 'c'], ['10', 'x'], ['11', 'y']]];
        yield 'insert without a list' => ['INSERT INTO users (name, id) FROM (FROM users u WHERE u.id > 1) x WHERE 1 = 0', [['1', 'a'], ['2', 'b'], ['3', 'c']]];
        yield 'insert without a list, by names' => ["INSERT INTO users (id, name) FROM (VALUES ('x', 10)) v (name, id)", [['1', 'a'], ['2', 'b'], ['3', 'c'], ['10', 'x']]];
        yield 'insert multi' => ["INSERT INTO users (id, name) VALUES (50, 'x'), (51, 'y')", [['1', 'a'], ['2', 'b'], ['3', 'c'], ['50', 'x'], ['51', 'y']]];
        yield 'insert default' => ['INSERT INTO users (id, name) VALUES (60, DEFAULT)', [['1', 'a'], ['2', 'b'], ['3', 'c'], ['60', null]]];
        yield 'insert with a number of ours' => ["INSERT INTO users (id, name) OVERRIDING SYSTEM VALUE VALUES (70, 'o')", [['1', 'a'], ['2', 'b'], ['3', 'c'], ['70', 'o']]];
        yield 'update by a row of another table' => ['UPDATE orders o CORRELATE (FROM users z WHERE z.id = 1) u ON u.id = o.user_id SET user_id = u.id + 1, total = 7', [['1', '2', '7'], ['2', '2', '7'], ['3', null, '7']]];
        yield 'update by rows of each' => ['UPDATE orders o CORRELATE orders x ON x.user_id = o.user_id SET total = x.sum(x.total), user_id = x.count()', [['1', '2', '30'], ['2', '2', '30'], ['3', '1', '5']]];
        yield 'update a row of values' => ['UPDATE orders SET (user_id, total) = (3, id * 2), id = id + 10 WHERE id > 1', [['1', '1', '10'], ['12', '3', '4'], ['13', '3', '6']]];
        yield 'update join' => ["UPDATE orders SET total = 0 FROM users u WHERE u.id = orders.user_id AND u.name = 'b'", [['1', '1', '10'], ['2', '1', '20'], ['3', '2', '0']]];
        yield 'update by its rows, after set' => ['UPDATE orders o SET total = x.sum(x.total), user_id = x.count() CORRELATE orders x ON x.user_id = o.user_id + 1', [['1', '1', '5'], ['2', '1', '5'], ['3', '0', null]]];
        yield 'update from, by its rows' => ['UPDATE orders o SET total = x.sum(x.total), user_id = x.count() FROM orders x WHERE x.user_id = o.user_id + 1', [['1', '1', '5'], ['2', '1', '5'], ['3', '2', '5']]];
        yield 'update from, how many' => ['UPDATE orders o SET total = 0 FROM orders x WHERE x.user_id = o.user_id AND x.count() > 1', [['1', '1', '0'], ['2', '1', '0'], ['3', '2', '5']]];
        yield 'update from the first rows' => ['UPDATE orders o SET total = x.count() FROM (FROM orders z ORDER BY z.id LIMIT 1) x WHERE x.user_id = o.user_id', [['1', '1', '1'], ['2', '1', '1'], ['3', '2', '5']]];
        yield 'update subq' => ['UPDATE orders SET total = u.max(u.id) CORRELATE users u WHERE orders.id = 1', [['1', '1', '3'], ['2', '1', '20'], ['3', '2', '5']]];
        yield 'delete using' => ["DELETE FROM orders USING users u WHERE u.id = orders.user_id AND u.name = 'b'", [['1', '1', '10'], ['2', '1', '20']]];
        yield 'delete in' => ["DELETE FROM orders CORRELATE (FROM users z WHERE z.name = 'b') u WHERE orders.user_id IN u.id", [['1', '1', '10'], ['2', '1', '20']]];
        yield 'delete what has no pair' => ['DELETE FROM orders o LEFT JOIN users u ON u.id = o.user_id AND u.name <> \'b\' WHERE u.id IS NULL', [['1', '1', '10'], ['2', '1', '20']]];
        yield 'delete by a pair or none' => ['DELETE FROM orders o LEFT JOIN orders b ON b.id = o.id + 1 WHERE b.id IS NULL OR b.total > 15', [['2', '1', '20']]];
        yield 'update by a left join' => ['UPDATE orders o LEFT JOIN users u ON u.id = o.total / 5 SET total = COALESCE(u.id, 0)', [['1', '1', '2'], ['2', '1', '0'], ['3', '2', '1']]];
        // of the table being changed: as it was before the statement
        yield 'delete by its own average' => ['DELETE FROM orders CORRELATE orders o WHERE orders.total < o.avg(o.total)', [['2', '1', '20']]];
        yield 'delete duplicates' => ['DELETE FROM orders USING orders b WHERE b.user_id = orders.user_id AND b.id < orders.id', [['1', '1', '10'], ['3', '2', '5']]];
        yield 'delete what its number says' => ['DELETE FROM orders CORRELATE orders o WHERE orders.id = 1 OR orders.id = 3 AND o.count() = 3', [['2', '1', '20']]];
        yield 'update by its own sum' => ['UPDATE orders SET total = o.sum(o.total) CORRELATE orders o ON o.id <= orders.id', [['1', '1', '10'], ['2', '1', '30'], ['3', '2', '35']]];
        yield 'update by the next row' => ['UPDATE orders a SET total = b.total FROM orders b WHERE b.id = a.id + 1', [['1', '1', '20'], ['2', '1', '5'], ['3', '2', '5']]];
        yield 'delete a portion' => ['DELETE FROM orders ORDER BY total DESC LIMIT 2', [['3', '2', '5']]];
        yield 'delete a portion of some' => ['DELETE FROM orders WHERE user_id = 1 ORDER BY id LIMIT 1', [['2', '1', '20'], ['3', '2', '5']]];
        yield 'delete a portion by another table' => ["DELETE FROM orders o USING users u WHERE u.id = o.user_id AND u.name = 'a' ORDER BY o.id DESC LIMIT 1", [['1', '1', '10'], ['3', '2', '5']]];
        yield 'update a portion' => ['UPDATE orders SET total = total + 1 ORDER BY total LIMIT 2', [['1', '1', '11'], ['2', '1', '20'], ['3', '2', '6']]];
    }

    /** @return iterable<string, array{string, string}> */
    public static function refused(): iterable
    {
        foreach ([
            'CREATE TABLE t (a integer NOT NULL, a text NULL)',
            'CREATE TABLE t (a, a) AS SELECT id, name FROM users',
            'CREATE VIEW v (a, a) AS SELECT id, name FROM users',
            'INSERT INTO t (a, a) VALUES (1, 2)',
            'INSERT INTO t (a, a) SELECT id, name FROM users',
            'INSERT INTO t (a) VALUES (1) ON CONFLICT (a) DO UPDATE SET a = 1, a = 2',
            'UPDATE t SET a = 1, a = 2',
            'UPDATE t SET a = 1, (b, a) = (1, 2)',
            'MERGE INTO t USING s ON s.id = t.id WHEN MATCHED THEN UPDATE SET a = 1, a = 2',
            'MERGE INTO t USING s ON s.id = t.id WHEN NOT MATCHED THEN INSERT (a, a) VALUES (1, 2)',
            'WITH x (a, a) AS (FROM users) SELECT x.a FROM x',
            'SELECT x.a FROM (SELECT id, name FROM users UNION SELECT id, name FROM users) x (a, a)',
        ] as $twice) {
            yield 'a column twice: ' . $twice => [$twice, 'The column "a" is given twice'];
        }

        yield 'natural join' => ['SELECT u.name FROM users u NATURAL JOIN orders o', 'write JOIN x USING (id)'];
        yield 'natural join without another name' => ['SELECT orders.total FROM users NATURAL LEFT JOIN orders', 'write JOIN x USING (id)'];
        yield 'series of dates without a step' => ["SELECT g FROM GENERATE_SERIES(DATE '2026-01-01', DATE '2026-01-02') g", 'A series of dates says its step'];
        yield 'series by 0' => ['SELECT g FROM GENERATE_SERIES(1, 3, 0) g', 'A series does not go on by a step of 0'];
        yield 'series of fractions' => ['SELECT g FROM GENERATE_SERIES(1.5, 3) g', 'of fractions — count from it'];
        yield 'an order of a change without a limit' => ['DELETE FROM orders ORDER BY id', 'which rows its LIMIT takes'];
        yield 'is true of a number' => ['SELECT 5 IS TRUE x', 'IS TRUE asks of a condition'];
        yield 'insert without columns' => ["INSERT INTO users VALUES (9, 'q')", 'Name the columns: INSERT INTO users (a, b) …, or describe the table'];
        yield 'union without columns' => ['SELECT x.id FROM (FROM users UNION FROM orders) x', 'which columns they have is not known'];
        yield 'window of a table' => ['SELECT o.id FROM orders o WHERE o.rank() OVER (ORDER BY o.id) = 1', 'is of a query x of FROM'];
        yield 'whose rows of an update' => ['UPDATE orders o SET total = SUM(x.total) FROM orders x WHERE x.id = o.id', 'Write x.count(), x.sum(x.total)'];
        yield 'more columns than values' => ['UPDATE orders SET (user_id, total) = (1, 2, 3)', '2 columns, 3 values'];
        yield 'a row from a query' => ['UPDATE orders SET (user_id, total) = (SELECT id, 7 FROM users)', 'A query stands in FROM and JOIN only'];
        yield 'no such day' => ["SELECT DATE '2026-02-30' d", 'There is no such day: 2026-02-30'];
        yield 'a day written otherwise' => ["SELECT DATE '30.01.2026' d", "A date is written DATE '2026-01-31'"];
        yield 'a filter of a rank' => ['SELECT RANK() FILTER (WHERE id > 1) OVER (ORDER BY id) r FROM orders', 'FILTER is for COUNT, SUM, AVG, MIN and MAX'];
        yield 'lateral' => ['SELECT u.name, x.total FROM users u JOIN LATERAL (SELECT o.total FROM orders o WHERE o.user_id = u.id LIMIT 1) x ON TRUE', 'LATERAL is not needed'];
        yield 'any' => ['SELECT name FROM users WHERE id = ANY (SELECT user_id FROM orders)', 'o.some(x = o.total)'];
        yield 'all' => ['SELECT id FROM orders WHERE total >= ALL (SELECT total FROM orders)', 'o.every(x < o.total)'];
        yield 'of two tables, whose is it' => ['SELECT x.id FROM (FROM orders o JOIN users u ON u.id = o.user_id) x', 'write x.o.id'];
        yield 'no such source inside' => ['SELECT x.z.id FROM (FROM orders o) x', '"x" has no source "z" inside'];
        yield 'a name in two subqueries' => ['SELECT o.id FROM (FROM orders o) a CROSS JOIN (FROM orders o) b', '"o" names a source in several subqueries: write x.o.column'];
        yield 'an order of a sum' => ['SELECT o.sum(o.id ORDER BY o.id) a FROM users u CORRELATE orders o', 'sum takes no ORDER BY'];
        yield 'a filter of every' => ['SELECT o.every(o.id > 1) FILTER (WHERE o.id > 2) a FROM users u CORRELATE orders o', 'every takes no FILTER'];
        yield 'a random by its name' => ['SELECT RANDOM() AS r, r + 1 AS s', '"r" is random'];
        yield 'a change nobody reads' => ['WITH d AS (DELETE FROM orders WHERE id = 3 RETURNING id) SELECT u.id FROM users u', 'Nobody reads "d"'];
        yield 'a change that returns nothing' => ['WITH d AS (DELETE FROM orders WHERE id = 3) SELECT d.id FROM d', 'add RETURNING id'];
        yield 'what a change does not return' => ['WITH d AS (DELETE FROM orders WHERE id = 3 RETURNING id) SELECT d.total FROM d', 'The change returns no "total"'];
        yield 'a query in IN' => ['SELECT name FROM users WHERE id IN (SELECT user_id FROM orders)', 'A query stands in FROM and JOIN only. Write CORRELATE orders o ON …, then id IN o.user_id'];
        yield 'a query without a list in IN' => ['SELECT name FROM users WHERE id IN (FROM orders)', 'A query stands in FROM and JOIN only'];
        yield 'a query as a value' => ['SELECT u.name, (SELECT MAX(o.total) FROM orders o WHERE o.user_id = u.id) m FROM users u', 'then its value: o.total, o.max(o.total), o.count()'];
        yield 'a query as an array' => ['SELECT ARRAY(SELECT id FROM users) x', 'then o.array_agg('];
        yield 'a list in EXISTS' => ['SELECT u.name FROM users u WHERE EXISTS (SELECT 1 FROM orders o WHERE o.user_id = u.id)', 'needs no SELECT: write (FROM orders o WHERE …) x'];
        yield 'a list in FROM' => ['SELECT x.t FROM (SELECT total * 2 AS t FROM orders) x', 'needs no SELECT: write (FROM orders o WHERE …) x'];
        yield 'a list in brackets' => ['SELECT x.t FROM ((SELECT total AS t FROM orders)) x', 'needs no SELECT'];
        yield 'a list in WITH' => ['WITH x AS (SELECT id FROM orders) SELECT x.id FROM x', 'needs no SELECT'];
        yield 'a list of different ones' => ['SELECT x.user_id FROM (SELECT DISTINCT user_id FROM orders) x', '(FROM orders o GROUP BY o.user_id) x'];
        yield 'a list of the first of each' => ['SELECT x.id FROM (SELECT DISTINCT ON (user_id) id FROM orders ORDER BY user_id) x', 'x.row_number() OVER ('];
        yield 'a list of no table' => ['SELECT x.a FROM (SELECT 1 AS a) x', '(VALUES (1, 2)) x (a, b)'];
        yield 'a list before a method' => ['SELECT u.name FROM users u WHERE (SELECT user_id FROM orders o).some(o.user_id = u.id)', 'needs no SELECT'];
        yield '* of a table that is not described' => ['SELECT * FROM users', 'name the columns, or describe it'];
    }

    /** @return list<list<string|null>> */
    private function table(string $name): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = ($this->pdo?->query('SELECT * FROM ' . $name) ?: throw new \LogicException('No connection.'))->fetchAll(PDO::FETCH_ASSOC);

        return self::sorted($rows);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<list<string|null>>
     */
    private static function sorted(array $rows): array
    {
        $result = array_map(
            static fn (array $row): array => array_map(static fn (mixed $v): ?string => is_scalar($v) ? (string) $v : null, array_values($row)),
            $rows,
        );
        sort($result);

        return $result;
    }

    private function db(): Connection
    {
        return new Connection($this->pdo ?? throw new \LogicException('No connection.'));
    }
}
