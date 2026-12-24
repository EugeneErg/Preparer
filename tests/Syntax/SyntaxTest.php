<?php

declare(strict_types=1);

namespace Tests\Syntax;

use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Query\DeleteQuery;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Query\UpdateQuery;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Union;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * The string syntax (docs/syntax.md) builds the same trees as the object API:
 * every case is written both ways and must compile to the same SQL and parameters.
 */
final class SyntaxTest extends TestCase
{
    private Table $users;
    private Table $orders;
    private Table $payments;
    private Table $oi;

    protected function setUp(): void
    {
        $this->users = new Table('users');
        $this->orders = new Table('orders');
        $this->payments = new Table('payments');
        $this->oi = new Table('order_items');
    }

    #[TestDox('C1. A filtered subquery; a field lifted out of it')]
    public function testC1(): void
    {
        [$o] = [$this->orders];
        $paid = Sql::rows("FROM {$o} WHERE {$o}.status = 'paid'");
        $string = Sql::select("SELECT {$o}.id FROM {$paid}");

        $paid2 = (new Rows())->from($o2 = new Table('orders'))->where($o2->getString('status')->equals('paid'));
        $objects = new SelectQuery(['id' => $o2->getInteger('id')], (new Rows())->from($paid2));

        $this->assertCompilesLike($objects, $string);
    }

    #[TestDox('C3, C4. Correlation by equality and with LIMIT')]
    public function testC3C4(): void
    {
        [$u, $o] = [$this->users, $this->orders];
        $string = Sql::select("
            SELECT {$u}.name, {$o}.total
            FROM {$u}
            JOIN (FROM {$o} WHERE {$o}.user_id = {$u}.id)
        ");
        $this->assertSql(
            'SELECT "t1"."name" AS "name", "t2"."c1" AS "total" FROM "users" AS "t1"
             INNER JOIN (SELECT "t3"."total" AS "c1", "t3"."user_id" AS "c2" FROM "orders" AS "t3") AS "t2" ON "t2"."c2" = "t1"."id"',
            $string,
        );

        [$u, $o] = [new Table('users'), new Table('orders')];
        $this->assertSql(
            'SELECT "t1"."name" AS "name", "t2"."c1" AS "last" FROM "users" AS "t1"
             INNER JOIN LATERAL (SELECT "t3"."id" AS "c1" FROM "orders" AS "t3" WHERE "t3"."user_id" = "t1"."id"
                 ORDER BY "t3"."created_at" DESC LIMIT 1) AS "t2" ON TRUE',
            Sql::select("
                SELECT {$u}.name, {$o}.id AS last
                FROM {$u}
                JOIN (FROM {$o} WHERE {$o}.user_id = {$u}.id ORDER BY {$o}.created_at DESC FETCH FIRST 1 ROWS ONLY)
            "),
        );
    }

    #[TestDox('C5. Sibling branches in any order')]
    public function testC5(): void
    {
        [$u, $o, $oi] = [$this->users, $this->orders, $this->oi];
        $string = Sql::select("
            SELECT {$u}.name, {$oi}.product_id AS product
            FROM {$u}
            JOIN (FROM {$oi} WHERE {$oi}.order_id = {$o}.id)
            JOIN (FROM {$o} WHERE {$o}.user_id = {$u}.id ORDER BY {$o}.created_at DESC FETCH FIRST 1 ROWS ONLY)
        ");

        $this->assertSql(
            'SELECT "t1"."name" AS "name", "t2"."c1" AS "product" FROM "users" AS "t1"
             INNER JOIN LATERAL (SELECT "t5"."id" AS "c1" FROM "orders" AS "t5" WHERE "t5"."user_id" = "t1"."id"
                 ORDER BY "t5"."created_at" DESC LIMIT 1) AS "t4" ON TRUE
             INNER JOIN (SELECT "t3"."product_id" AS "c1", "t3"."order_id" AS "c2" FROM "order_items" AS "t3") AS "t2"
                 ON "t2"."c2" = "t4"."c1"',
            $string,
        );
    }

    #[TestDox('C7. COUNT(*) of the query itself; a condition on it goes to HAVING')]
    public function testC7(): void
    {
        $o = $this->orders;
        $this->assertSql(
            'SELECT "t1"."user_id" AS "user", COUNT(*) AS "cnt" FROM "orders" AS "t1" GROUP BY "t1"."user_id" HAVING COUNT(*) > $1',
            Sql::select("SELECT {$o}.user_id AS user, COUNT(*) AS cnt FROM {$o} WHERE COUNT(*) > 5 GROUP BY {$o}.user_id"),
            [5],
        );
    }

    #[TestDox('C8. CORRELATE and {$query}.count()')]
    public function testC8(): void
    {
        [$u, $o, $p] = [$this->users, $this->orders, $this->payments];
        $ordersQ = Sql::rows("FROM {$o} WHERE {$o}.user_id = {$u}.id");
        $paymentsQ = Sql::rows("FROM {$p} WHERE {$p}.user_id = {$u}.id");
        $string = Sql::select("
            SELECT {$u}.name, {$ordersQ}.count() AS orders, {$paymentsQ}.count() AS payments
            FROM {$u}
            CORRELATE {$ordersQ}
            CORRELATE {$paymentsQ}
        ");

        $this->assertSql(
            'SELECT "t1"."name" AS "name", COALESCE("t2"."c1", 0) AS "orders", COALESCE("t4"."c1", 0) AS "payments"
             FROM "users" AS "t1"
             LEFT JOIN (SELECT COUNT(*) AS "c1", "t3"."user_id" AS "c2" FROM "orders" AS "t3" GROUP BY "t3"."user_id") AS "t2"
                 ON "t2"."c2" = "t1"."id"
             LEFT JOIN (SELECT COUNT(*) AS "c1", "t5"."user_id" AS "c2" FROM "payments" AS "t5" GROUP BY "t5"."user_id") AS "t4"
                 ON "t4"."c2" = "t1"."id"',
            $string,
        );
    }

    #[TestDox('C17. Nested aggregates: {$ordersQ}.sum({$itemsQ}.count())')]
    public function testC17(): void
    {
        [$u, $o, $oi] = [$this->users, $this->orders, $this->oi];
        $itemsQ = Sql::rows("FROM {$oi} WHERE {$oi}.order_id = {$o}.id");
        $ordersQ = Sql::rows("FROM {$o} CORRELATE {$itemsQ} WHERE {$o}.user_id = {$u}.id");
        $string = Sql::select("SELECT {$u}.name, {$ordersQ}.sum({$itemsQ}.count()) AS items FROM {$u} CORRELATE {$ordersQ}");

        $this->assertSql(
            'SELECT "t1"."name" AS "name", "t2"."c1" AS "items" FROM "users" AS "t1"
             LEFT JOIN (SELECT SUM(COALESCE("t4"."c1", 0)) AS "c1", "t3"."user_id" AS "c2" FROM "orders" AS "t3"
                 LEFT JOIN (SELECT COUNT(*) AS "c1", "t5"."order_id" AS "c2" FROM "order_items" AS "t5" GROUP BY "t5"."order_id") AS "t4"
                     ON "t4"."c2" = "t3"."id"
                 GROUP BY "t3"."user_id") AS "t2" ON "t2"."c2" = "t1"."id"',
            $string,
        );
    }

    #[TestDox('C12. Values; C13. a union needs typed columns for NULL fill (С2)')]
    public function testValuesAndUnion(): void
    {
        $v = new Values(['id' => 1, 'is_new' => false], ['id' => 2, 'is_new' => true]);
        $this->assertSql(
            'SELECT "t1"."id" AS "id" FROM (VALUES (CAST($1 AS bigint), CAST($2 AS boolean)), ($3, $4)) AS "t1" ("id", "is_new")
             WHERE "t1"."is_new"',
            Sql::select("SELECT {$v}.id FROM {$v} WHERE {$v}.is_new"),
            [1, false, 2, true],
        );

        $clients = new Table('clients');
        $partners = new Table('partners');
        $u = new Union(
            false,
            Sql::select("SELECT {$clients}.name, {$clients}.email FROM {$clients}"),
            Sql::select("SELECT {$partners}.name FROM {$partners}"),
        );

        try {
            (new PostgresCompiler())->compile(Sql::select("SELECT {$u}.name, {$u}.email FROM {$u}"));
            self::fail('An untyped column cannot be NULL-filled.');
        } catch (PlacementException $e) {
            self::assertSame(PlacementError::TypeUnknown, $e->error);
        }

        $email = $u->getString('email');
        $this->assertSql(
            'SELECT "t1"."name" AS "name", "t1"."email" AS "email" FROM (
                SELECT "t3"."name" AS "name", "t3"."email" AS "email" FROM "clients" AS "t3"
                UNION ALL SELECT "t5"."name" AS "name", CAST(NULL AS text) AS "email" FROM "partners" AS "t5") AS "t1"',
            Sql::select("SELECT {$u}.name, {$email} AS email FROM {$u}"),
        );
    }

    #[TestDox('A union written inline in FROM; plain table names with aliases, as in SQL')]
    public function testPlainSql(): void
    {
        $this->assertSql(
            'SELECT "t1"."name" AS "name", "t2"."c1" AS "total" FROM "users" AS "t1"
             INNER JOIN (SELECT "t3"."total" AS "c1", "t3"."user_id" AS "c2" FROM "orders" AS "t3") AS "t2" ON "t2"."c2" = "t1"."id"',
            Sql::select('SELECT u.name, o.total FROM users u JOIN (FROM orders o WHERE o.user_id = u.id) x'),
        );

        $this->assertSql(
            'SELECT "t1"."name" AS "name" FROM (SELECT "t3"."name" AS "name" FROM "clients" AS "t3"
             UNION ALL SELECT "t5"."name" AS "name" FROM "partners" AS "t5") AS "t1"',
            Sql::select('SELECT q.name FROM (SELECT c.name FROM clients c UNION ALL SELECT p.name FROM partners p) q'),
        );
    }

    #[TestDox('DELETE and UPDATE … WHERE a AND (b OR c) touch no other rows: the OR keeps its parentheses')]
    public function testOrInModifying(): void
    {
        foreach (['DELETE FROM orders', 'UPDATE orders SET total = 0'] as $head) {
            $sql = (new PostgresCompiler())->compile(Sql::statement($head . ' WHERE user_id = 1 AND (id = 2 OR id = 3)'))->sql;
            self::assertMatchesRegularExpression('/"user_id" = \\$\\d AND \\(\\("t1"\\."id" = \\$\\d\\) OR \\("t1"\\."id" = \\$\\d\\)\\)$/', $sql);
        }
    }

    #[TestDox('(a, b), SELECT *, names of the list: what is not known or has two meanings is refused')]
    public function testListErrors(): void
    {
        $users = new Table('users', columns: ['id' => Column::integer(), 'name' => Column::text()]);

        foreach ([
            'Two columns are named "id"' => static fn (): SelectQuery => Sql::select("SELECT * FROM {$users} a JOIN {$users} b ON a.id = b.id"),
            'a column and a name of the select list' => static fn (): SelectQuery => Sql::select("SELECT id + 1 AS name FROM {$users} GROUP BY name"),
        ] as $message => $build) {
            try {
                $build();
                self::fail($message);
            } catch (\EugeneErg\Preparer\Syntax\SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        foreach ([
            'SELECT id FROM orders WHERE (user_id, id) > 1' => 'as many values in brackets: 2 here',
            'SELECT id FROM orders WHERE (user_id, id) IN ((1, 2, 3))' => 'as many values in brackets: 2 here',
            'SELECT (1, 2) AS x' => 'It is no value by itself',
            'SELECT *' => 'there is no FROM',
            'SELECT u.id, o.id FROM users u JOIN orders o ON o.user_id = u.id' => 'Two columns are named "id"',
            'SELECT UPPER(name) AS name, COUNT(*) AS c FROM users GROUP BY name' => 'a column and a name of the select list',
            'SELECT name FROM users ORDER BY 2' => 'no column number 2',
            'SELECT id FROM users LIMIT 1 UNION SELECT id FROM orders' => 'are of the whole UNION; for one part put it into brackets',
            'SELECT id FROM users UNION SELECT id, total FROM orders' => 'the same number of columns: 2 here, 1 in the first',
            'SELECT id % 2 m FROM users' => 'Write MOD(a, b)',
            'SELECT id FROM users UNION SELECT id FROM orders FOR UPDATE' => 'are not locked',
        ] as $sql => $message) {
            try {
                Sql::select($sql);
                self::fail($sql);
            } catch (\EugeneErg\Preparer\Syntax\SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        $this->expectExceptionMessage('A row of 2 values is compared with one of 1.');
        Sql::row($users->id, $users->name)->in([1]);
    }

    #[TestDox('(a, b) > (x, y): a row in PostgreSQL, whose index reads it; taken apart in MySQL, whose index does not')]
    public function testRowOrder(): void
    {
        $orders = new Table('orders', columns: ['id' => Column::integer(), 'total' => Column::integer()]);
        $object = new SelectQuery(['id' => $orders->id], (new Rows())->from($orders)->where(Sql::row($orders->total, $orders->id)->greater([5, 7])));

        foreach ([$object, Sql::select("SELECT {$orders}.id FROM {$orders} WHERE ({$orders}.total, {$orders}.id) > (5, 7)")] as $query) {
            self::assertStringEndsWith('WHERE ("t1"."total", "t1"."id") > ($1, $2)', (new PostgresCompiler())->compile($query)->sql);
            self::assertStringEndsWith(
                'WHERE (`t1`.`total` >= ?) AND ((`t1`.`total` > ?) OR (`t1`.`id` > ?))',
                (new \EugeneErg\Preparer\Compiler\MySqlCompiler())->compile($query)->sql,
            );
        }
    }

    #[TestDox('DISTINCT ON is itself in PostgreSQL and ROW_NUMBER() in MySQL')]
    public function testDistinctOn(): void
    {
        $query = Sql::select('SELECT DISTINCT ON (user_id) user_id, id FROM orders ORDER BY user_id, total DESC LIMIT 5');
        self::assertSame(
            'SELECT DISTINCT ON ("t1"."user_id") "t1"."user_id" AS "user_id", "t1"."id" AS "id" FROM "orders" AS "t1" ORDER BY "t1"."user_id", "t1"."total" DESC LIMIT 5',
            (new PostgresCompiler())->compile($query)->sql,
        );
        self::assertStringContainsString('ROW_NUMBER() OVER (PARTITION BY `t1`.`user_id`', (new \EugeneErg\Preparer\Compiler\MySqlCompiler())->compile($query)->sql);
    }

    #[TestDox('CORRELATE in the wrong place says what to write')]
    public function testCorrelateErrors(): void
    {
        foreach ([
            'SELECT u.name FROM users u CORRELATE JOIN orders o ON o.user_id = u.id' => 'Write CORRELATE x ON …',
            'SELECT o.count() AS n FROM users u JOIN orders o ON o.user_id = u.id' => 'attached by CORRELATE o ON',
            'SELECT u.name FROM users u JOIN orders o ON o.user_id = u.id WHERE u.id IN o.user_id' => 'a column of a source attached by CORRELATE',
            'SELECT u.name FROM users u JOIN orders o ON o.user_id = u.id WHERE EXISTS o' => 'a source attached by CORRELATE',
            'SELECT z.count() AS n FROM users u' => 'No source named "z"',
            'SELECT * FROM users u' => 'name the columns',
        ] as $sql => $message) {
            try {
                Sql::select($sql);
                self::fail($sql);
            } catch (\EugeneErg\Preparer\Syntax\SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    #[TestDox('C19, C20. CORRELATE on a table; S1. EXISTS')]
    public function testCorrelateTableAndExists(): void
    {
        $emp = new Table('employees');
        $boss = $emp->copy();
        $this->assertSql(
            'SELECT "t1"."name" AS "name", (SELECT "t3"."name" FROM "employees" AS "t3" WHERE "t3"."id" = "t1"."boss_id") AS "boss"
             FROM "employees" AS "t1"',
            Sql::select("SELECT {$emp}.name, {$boss}.name AS boss FROM {$emp} CORRELATE {$boss} ON {$boss}.id = {$emp}.boss_id"),
        );

        [$u, $o] = [$this->users, $this->orders];
        $this->assertSql(
            'SELECT "t1"."name" AS "name" FROM "users" AS "t1" WHERE EXISTS (SELECT 1 FROM "orders" AS "t3" WHERE "t3"."user_id" = "t1"."id")',
            Sql::select("SELECT {$u}.name FROM {$u} WHERE EXISTS (FROM {$o} WHERE {$o}.user_id = {$u}.id)"),
        );
    }

    #[TestDox('D1–D6. INSERT, UPDATE, DELETE')]
    public function testModifying(): void
    {
        [$u, $o] = [new Table('dml_users'), new Table('dml_orders')];
        $archive = new Table('dml_archive');

        $this->assertSql(
            'INSERT INTO "dml_archive" ("id", "total") SELECT "t1"."c1" AS "id", "t1"."c2" AS "total"
             FROM (SELECT "t2"."id" AS "c1", "t2"."total" AS "c2" FROM "dml_orders" AS "t2" WHERE "t2"."status" = $1) AS "t1"',
            Sql::insert("INSERT INTO {$archive} (id, total) SELECT {$o}.id, {$o}.total FROM (FROM {$o} WHERE {$o}.status = 'paid')"),
            ['paid'],
        );
        $this->assertSql(
            'INSERT INTO "dml_users" ("id", "name") VALUES ($1, $2) RETURNING "id" AS "id"',
            Sql::insert("INSERT INTO {$u} (id, name) VALUES (4, 'Dan') RETURNING {$u}.id"),
            [4, 'Dan'],
        );

        [$u, $o] = [new Table('dml_users'), new Table('dml_orders')];
        $ordersQ = Sql::rows("FROM {$o} WHERE {$o}.user_id = {$u}.id");
        $this->assertSql(
            'UPDATE "dml_users" AS "t1" SET "orders_count" = (SELECT COUNT(*) FROM "dml_orders" AS "t3" WHERE "t3"."user_id" = "t1"."id")',
            Sql::update("UPDATE {$u} CORRELATE {$ordersQ} SET orders_count = {$ordersQ}.count()"),
        );

        [$u, $o] = [new Table('dml_users'), new Table('dml_orders')];
        $this->assertSql(
            'UPDATE "dml_orders" AS "t1" SET "user_name" = (SELECT "t3"."name" FROM "dml_users" AS "t3" WHERE "t3"."id" = "t1"."user_id")
             WHERE EXISTS (SELECT 1 FROM "dml_users" AS "t3" WHERE "t3"."id" = "t1"."user_id")',
            Sql::update("UPDATE {$o} SET user_name = {$u}.name FROM {$u} WHERE {$u}.id = {$o}.user_id"),
        );

        [$u, $o] = [new Table('dml_users'), new Table('dml_orders')];
        $this->assertSql(
            'UPDATE "dml_users" AS "t1" SET "name" = $1
             WHERE EXISTS (SELECT 1 FROM "dml_orders" AS "t3" WHERE "t3"."user_id" = "t1"."id" AND "t3"."status" = $2)',
            Sql::update("UPDATE {$u} JOIN {$o} ON {$o}.user_id = {$u}.id SET name = 'vip' WHERE {$o}.status = 'paid'"),
            ['vip', 'paid'],
        );

        [$u, $o] = [new Table('dml_users'), new Table('dml_orders')];
        $ordersQ = Sql::rows("FROM {$o} WHERE {$o}.user_id = {$u}.id");
        $this->assertSql(
            'DELETE FROM "dml_users" AS "t1" WHERE (SELECT COUNT(*) FROM "dml_orders" AS "t3" WHERE "t3"."user_id" = "t1"."id") = $1',
            Sql::delete("DELETE FROM {$u} CORRELATE {$ordersQ} WHERE {$ordersQ}.count() = 0"),
            [0],
        );
    }

    #[TestDox('С1. Three ways to give a value: bindings, the wrapper, deferred bind()')]
    public function testValues(): void
    {
        $u = $this->users;
        $q = new Sql();
        $expected = 'SELECT "t1"."id" AS "id" FROM "users" AS "t1" WHERE "t1"."name" = $1';

        $this->assertSql($expected, Sql::select("SELECT {$u}.id FROM {$u} WHERE {$u}.name = :name", ['name' => "O'Hara"]), ["O'Hara"]);
        $name = "O'Hara";
        $this->assertSql($expected, Sql::select("SELECT {$u}.id FROM {$u} WHERE {$u}.name = {$q($name)}"), ["O'Hara"]);

        $compiled = (new PostgresCompiler())->compile(Sql::select("SELECT {$u}.id FROM {$u} WHERE {$u}.name = :name"));
        self::assertSame($expected, $compiled->sql);
        self::assertSame(['name'], $compiled->unbound());
        self::assertSame(["O'Hara"], $compiled->bind(['name' => "O'Hara"])->params);
    }

    #[TestDox('Mixing: a string condition inside an object query')]
    public function testFragment(): void
    {
        [$u, $o] = [$this->users, $this->orders];
        $ordersQ = (new Rows())->from($o, $o->getInteger('user_id')->equals($u->getInteger('id')));
        $q = new SelectQuery(['name' => $u->getString('name')], (new Rows())->from($u)->from($ordersQ, joinType: JoinType::Correlate)
            ->where(Sql::condition("{$ordersQ}.count() > 1 OR {$u}.name = :name", ['name' => 'Ann'])));

        $this->assertSql(
            'SELECT "t1"."name" AS "name" FROM "users" AS "t1"
             WHERE ((SELECT COUNT(*) FROM "orders" AS "t3" WHERE "t3"."user_id" = "t1"."id") > $1) OR ("t1"."name" = $2)',
            $q,
            [1, 'Ann'],
        );
    }

    #[TestDox('PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY x): the fraction from 0 to 1, one value, a number for CONT')]
    public function testPercentiles(): void
    {
        $this->assertSql(
            'SELECT PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY "t1"."total") FILTER (WHERE "t1"."id" > $1) AS "m" FROM "orders" AS "t1"',
            Sql::select('SELECT PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY total) FILTER (WHERE id > 7) m FROM orders'),
            [7],
        );
        $this->assertSyntaxError('from 0 to 1', 'SELECT PERCENTILE_CONT(50) WITHIN GROUP (ORDER BY total) m FROM orders');
        $this->assertSyntaxError('is a number from 0 to 1', 'SELECT PERCENTILE_CONT(total) WITHIN GROUP (ORDER BY total) m FROM orders');
        $this->assertSyntaxError('the fraction, then the one value', 'SELECT PERCENTILE_DISC(0.5) m FROM orders');
        $this->assertSyntaxError('of numbers, not of string', "SELECT PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY LOWER(code)) m FROM orders");
        $this->assertSyntaxError('Write PERCENTILE_CONT(0.5)', 'SELECT MEDIAN(total) m FROM orders');
    }

    #[TestDox('shop.users in every statement; DATE and TIMESTAMP of the type they say')]
    public function testSchemasAndDates(): void
    {
        $this->assertSql(
            'SELECT "t1"."name" AS "name" FROM "shop"."users" AS "t1" INNER JOIN "log"."users" AS "t2" ON "t2"."id" = "t1"."id"',
            Sql::select('SELECT users.name FROM shop.users JOIN log.users l ON l.id = users.id'),
        );
        $this->assertSql('INSERT INTO "shop"."users" ("id") VALUES ($1)', Sql::insert('INSERT INTO shop.users (id) VALUES (1)'), [1]);
        $this->assertSql('DELETE FROM "shop"."users" AS "t1" WHERE "t1"."id" = $1', Sql::delete('DELETE FROM shop.users WHERE id = 1'), [1]);
        // a name of WITH is without a schema
        self::assertStringContainsString('"shop"."t"', (new PostgresCompiler())->compile(Sql::select('WITH t AS (FROM b) SELECT x.a, t.a b FROM shop.t x CROSS JOIN t'))->sql);
        $this->assertSql(
            'SELECT "t1"."id" AS "id" FROM "orders" AS "t1" WHERE "t1"."day" = CAST($1 AS date) AND "t1"."at" > CAST($2 AS timestamp) AND "t1"."at" < CAST($3 AS timestamptz)',
            Sql::select("SELECT id FROM orders WHERE day = DATE '2026-01-02' AND at > TIMESTAMP '2026-01-02 10:00:00' AND at < TIMESTAMP '2026-01-03 10:00:00+02:00'"),
            ['2026-01-02', '2026-01-02 10:00:00', '2026-01-03 10:00:00.000000+02:00'],
        );
    }

    #[TestDox('JSON_OBJECT and the others: keys and values, an order and a filter only where rows are gathered')]
    public function testJsonBuilding(): void
    {
        $this->assertSql(
            'SELECT jsonb_build_object(\'id\', "t1"."id", \'a\', CAST($1 AS text)) AS "j", jsonb_agg("t1"."id" ORDER BY "t1"."total") AS "k" FROM "orders" AS "t1" GROUP BY "t1"."id"',
            Sql::select("SELECT JSON_OBJECT('id' VALUE id, 'a' VALUE 'x') j, JSON_ARRAYAGG(id ORDER BY total NULL ON NULL) k FROM orders GROUP BY id"),
            ['x'],
        );
        $this->assertSyntaxError("Write JSON_OBJECT('id' VALUE x", "SELECT JSON_OBJECT('id', id) j FROM orders");
        $this->assertSyntaxError('The key "id" is given twice', "SELECT JSON_OBJECT('id' VALUE id, 'id' VALUE 1) j FROM orders");
        $this->assertSyntaxError('A key of JSON_OBJECT is a text', 'SELECT JSON_OBJECT(code VALUE id) j FROM orders');
        $this->assertSyntaxError('without keys', "SELECT JSON_ARRAY('id' VALUE id) j FROM orders");
        $this->assertSyntaxError('are for JSON_ARRAYAGG and JSON_OBJECTAGG', 'SELECT JSON_ARRAY(id ORDER BY id) j FROM orders');
        $this->assertSyntaxError('JSON_OBJECTAGG has no order and keeps NULLs', 'SELECT JSON_OBJECTAGG(code VALUE id ABSENT ON NULL) j FROM orders');
    }

    #[TestDox('INSERT … DEFAULT VALUES; IS TRUE in brackets of its own')]
    public function testSmallStandard(): void
    {
        $this->assertSql('INSERT INTO "logs" DEFAULT VALUES', Sql::insert('INSERT INTO logs DEFAULT VALUES'));
        self::assertSame('INSERT INTO `logs` () VALUES ()', (new \EugeneErg\Preparer\Compiler\MySqlCompiler())->compile(Sql::insert('INSERT INTO logs DEFAULT VALUES'))->sql);
        $this->assertSql('SELECT "t1"."id" AS "id" FROM "orders" AS "t1" WHERE NOT ("t1"."paid" IS TRUE)', Sql::select('SELECT id FROM orders WHERE paid IS NOT TRUE'));
        $this->assertSyntaxError('no names before it', 'INSERT INTO logs (id) DEFAULT VALUES');
        $this->assertSyntaxError('2 column names for 1 columns', 'SELECT x.a FROM (SELECT id FROM users UNION SELECT id FROM orders) x (a, b)');
        $this->assertSyntaxError('OVERLAPS is of periods of time', 'SELECT (1, 2) OVERLAPS (3, 4) r');
    }

    #[TestDox('OVERRIDING SYSTEM VALUE, USER VALUE; (a, b) = … in an upsert')]
    public function testOverriding(): void
    {
        $system = Sql::insert("INSERT INTO users (id, name) OVERRIDING SYSTEM VALUE VALUES (7, 'o')");
        $this->assertSql('INSERT INTO "users" ("id", "name") OVERRIDING SYSTEM VALUE VALUES ($1, $2)', $system, [7, 'o']);
        self::assertSame('INSERT INTO `users` (`id`, `name`) VALUES (?, ?)', (new \EugeneErg\Preparer\Compiler\MySqlCompiler())->compile($system)->sql);
        $this->assertSql(
            'INSERT INTO "users" ("id", "name") OVERRIDING USER VALUE VALUES ($1, $2) ON CONFLICT ("id") DO UPDATE SET "name" = EXCLUDED."name", "visits" = $3',
            Sql::insert("INSERT INTO users (id, name) OVERRIDING USER VALUE VALUES (7, 'o') ON CONFLICT (id) DO UPDATE SET (name, visits) = (excluded.name, 1)"),
            [7, 'o', 1],
        );
    }

    #[TestDox('Every string of SQL is said to be one to an IDE, and is looked at by the PHPStan rule')]
    public function testSqlIsSaid(): void
    {
        $said = [];

        foreach ((new \ReflectionClass(Sql::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $first = $method->getParameters()[0] ?? null;

            if ($first?->getName() !== 'sql' || str_contains((string) $method->getDocComment(), '@internal')) {
                continue;
            }

            self::assertSame(['SQL'], ($first->getAttributes(\JetBrains\PhpStorm\Language::class)[0] ?? null)?->getArguments(), $method->getName());
            $said[] = $method->getName();
        }

        self::assertEqualsCanonicalizing(\EugeneErg\Preparer\PHPStan\InterpolationRule::METHODS, $said);
    }

    #[TestDox('Errors: position of a syntax error, unused binding, ambiguous column, unknown name')]
    public function testErrors(): void
    {
        $u = $this->users;
        $this->assertSyntaxError('At line 2, column', "SELECT {$u}.name\n  FORM {$u}");
        // how long {$u} is in the code is not known: no column after it, and the place is shown
        $this->assertSyntaxError('(docs/routines.md). At line 1: …{…} FROM {users} u WHERE ▸foo(1) AND u.name = \'…\'', "SELECT {$u->name} FROM {$u} u WHERE foo(1) AND u.name = 'secret'");
        $this->assertSyntaxError('(docs/routines.md). At line 2, column 7: WHERE ▸foo(1)', "SELECT {$u}.name FROM {$u}\nWHERE foo(1)");
        $this->assertSyntaxError('At line 1, column 39: … FROM users u WHERE id   ▸LIKES 5', 'SELECT u.name FROM users u WHERE id   LIKES 5');
        $this->assertSyntaxError("At line 1, column 31: …ELECT '…' AS \"имя\" WHERE ▸foo(1)", 'SELECT \'слово\' AS "имя" WHERE foo(1)');
        $this->assertSyntaxError('Bindings not used in the string: id', "SELECT {$u}.name FROM {$u}", ['id' => 1]);
        $this->assertSyntaxError('Column "name" is ambiguous', 'SELECT name FROM users JOIN orders ON orders.user_id = users.id');
        $this->assertSyntaxError('No source named "x"', 'SELECT x.name FROM users');
        $this->assertSyntaxError('needs a name', "SELECT {$u}.id + 1 FROM {$u}");
    }

    #[TestDox('(VALUES …) AS v (a, b): the columns are named, the rows are of one width, a column is of one type')]
    public function testRowsInFrom(): void
    {
        $this->assertSql(
            'SELECT "t1"."name" AS "name" FROM "users" AS "t1"
             INNER JOIN (VALUES (CAST($1 AS bigint), CAST($2 AS text)), ($3, $4)) AS "t2" ("id", "kind") ON "t1"."id" = "t2"."id"',
            Sql::select("SELECT u.name FROM users u JOIN (VALUES (1, 'a'), (2, 'b')) AS v (id, kind) USING (id)"),
            [1, 'a', 2, 'b'],
        );
        $this->assertSyntaxError('Name the columns of the rows', 'SELECT v.a FROM (VALUES (1), (2)) v');
        $this->assertSyntaxError('2 values for 1 columns', 'SELECT v.a FROM (VALUES (1), (2, 3)) v (a)');
        $this->assertSyntaxError('Two columns of the rows have one name', 'SELECT v.a FROM (VALUES (1, 2)) v (a, A)');
        $this->assertSyntaxError('The rows have no column "z"', 'SELECT v.z FROM (VALUES (1)) v (a)');

        $this->expectException(\EugeneErg\Preparer\Exception\PlacementException::class);
        $this->expectExceptionMessage('of different types, integer and string');
        Sql::select("SELECT v.a FROM (VALUES (1), ('x')) v (a)");
    }

    #[TestDox('FETCH FIRST n ROWS WITH TIES: native in PostgreSQL from 13, of an order only')]
    public function testWithTies(): void
    {
        $this->assertSql(
            'SELECT "t1"."id" AS "id" FROM "orders" AS "t1" ORDER BY "t1"."total" DESC OFFSET 1 ROWS FETCH FIRST 3 ROWS WITH TIES',
            Sql::select('SELECT id FROM orders o ORDER BY o.total DESC OFFSET 1 ROWS FETCH FIRST 3 ROWS WITH TIES'),
        );
        $this->assertSyntaxError('WITH TIES takes the rows equal to the last one by ORDER BY', 'SELECT id FROM orders FETCH FIRST 3 ROWS WITH TIES');
        $this->expectException(\InvalidArgumentException::class);
        new \EugeneErg\Preparer\Source\Rows(ties: true);
    }

    #[TestDox('Frames: by intervals, GROUPS, EXCLUDE; native in PostgreSQL, a query inside and pieces in MySQL')]
    public function testFrames(): void
    {
        $this->assertSql(
            'SELECT SUM("t1"."total") OVER (ORDER BY "t1"."at" RANGE BETWEEN INTERVAL \'168 hours\' PRECEDING AND CURRENT ROW) AS "s" FROM "orders" AS "t1"',
            Sql::select("SELECT SUM(total) OVER (ORDER BY at RANGE INTERVAL '7' DAY PRECEDING) s FROM orders"),
        );
        $this->assertSql(
            'SELECT COUNT(*) OVER (ORDER BY "t1"."total" GROUPS BETWEEN 1 PRECEDING AND 1 FOLLOWING EXCLUDE TIES) AS "s" FROM "orders" AS "t1"',
            Sql::select('SELECT COUNT(*) OVER (ORDER BY total GROUPS BETWEEN 1 PRECEDING AND 1 FOLLOWING EXCLUDE TIES) s FROM orders'),
        );
        $mysql = static fn (\EugeneErg\Preparer\Query\Statement $q): string => (new \EugeneErg\Preparer\Compiler\MySqlCompiler())->compile($q)->sql;
        self::assertSame(
            'SELECT SUM(`t2`.`w2`) OVER (ORDER BY CAST(`t2`.`w1` AS SIGNED) RANGE BETWEEN 1 PRECEDING AND CURRENT ROW) AS `s` FROM (SELECT DENSE_RANK() OVER (ORDER BY `t1`.`user_id` IS NULL, `t1`.`user_id`) AS `w1`, `t1`.`total` AS `w2` FROM `orders` AS `t1`) AS `t2`',
            $mysql(Sql::select('SELECT SUM(total) OVER (ORDER BY user_id GROUPS 1 PRECEDING) s FROM orders')),
        );
        self::assertSame(
            'SELECT SUM(`t1`.`total`) OVER (ORDER BY `t1`.`at` RANGE BETWEEN INTERVAL 1 MONTH PRECEDING AND CURRENT ROW) AS `s` FROM `orders` AS `t1`',
            $mysql(Sql::select("SELECT SUM(total) OVER (ORDER BY at RANGE INTERVAL '1' MONTH PRECEDING) s FROM orders")),
        );
        $this->assertSyntaxError('by time — RANGE', "SELECT COUNT(*) OVER (ORDER BY id ROWS INTERVAL '1' DAY PRECEDING) s FROM orders");
        $this->assertSyntaxError('is not negative', "SELECT COUNT(*) OVER (ORDER BY at RANGE INTERVAL '-1' DAY PRECEDING) s FROM orders");
        $this->assertSyntaxError('it is a date', "SELECT COUNT(*) OVER (ORDER BY DATE '2026-01-01' RANGE 1 PRECEDING) s FROM orders");
        $this->assertSyntaxError('GROUPS are of rows equal by the order', 'SELECT COUNT(*) OVER (GROUPS 1 PRECEDING) s FROM orders');
    }

    #[TestDox('IGNORE NULLS: PostgreSQL 19 has its own, the others number the values in a query inside')]
    public function testIgnoreNulls(): void
    {
        $query = Sql::select('SELECT LAG(total, 1, 0) IGNORE NULLS OVER (ORDER BY id) p FROM orders');
        self::assertSame(
            'SELECT LAG("t1"."total", 1, $1) IGNORE NULLS OVER (ORDER BY "t1"."id") AS "p" FROM "orders" AS "t1"',
            (new \EugeneErg\Preparer\Compiler\PostgresCompiler(version: '19.0'))->compile($query)->sql,
        );
        self::assertStringContainsString(
            'FROM (SELECT "t1"."total" AS "w1", COUNT("t1"."total") OVER (ORDER BY "t1"."id" ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS "w2" FROM "orders" AS "t1") AS "t2"',
            (new \EugeneErg\Preparer\Compiler\PostgresCompiler())->compile($query)->sql,
        );
        $this->assertSql('SELECT LAG("t1"."total", 1) OVER (ORDER BY "t1"."id") AS "p" FROM "orders" AS "t1"', Sql::select('SELECT LAG(total) RESPECT NULLS OVER (ORDER BY id) p FROM orders'));
        $this->assertSyntaxError('IGNORE NULLS is for LAG', 'SELECT SUM(total) IGNORE NULLS OVER (ORDER BY id) p FROM orders');
    }

    #[TestDox('WINDOW w AS (…): written where it is used; a window stands on the ones before it and adds what they have not')]
    public function testNamedWindows(): void
    {
        $this->assertSql(
            'SELECT RANK() OVER (PARTITION BY "t1"."user_id" ORDER BY "t1"."total") AS "r", COUNT(*) OVER (PARTITION BY "t1"."user_id") AS "n" FROM "orders" AS "t1"',
            Sql::select('SELECT RANK() OVER (w ORDER BY total) r, COUNT(*) OVER w n FROM orders WINDOW w AS (PARTITION BY user_id)'),
        );
        $this->assertSyntaxError('No window is named "w"', 'SELECT RANK() OVER w r FROM orders');
        $this->assertSyntaxError('No window is named "v"', 'SELECT RANK() OVER w r FROM orders WINDOW w AS (v ORDER BY id), v AS (PARTITION BY user_id)');
        $this->assertSyntaxError('Two windows are named "W"', 'SELECT id FROM orders WINDOW w AS (ORDER BY id), W AS (ORDER BY total)');
        $this->assertSyntaxError('PARTITION BY is of w itself', 'SELECT RANK() OVER (w PARTITION BY id) r FROM orders WINDOW w AS (ORDER BY id)');
        $this->assertSyntaxError('w has an ORDER BY of its own', 'SELECT RANK() OVER (w ORDER BY id) r FROM orders WINDOW w AS (ORDER BY id)');
        $this->assertSyntaxError('w has a frame', 'SELECT SUM(id) OVER (w) r FROM orders WINDOW w AS (ORDER BY id ROWS 1 PRECEDING)');
    }

    #[TestDox('USING: the name alone is the one column of both sides; two on the left are ambiguous')]
    public function testUsing(): void
    {
        $join = 'FROM "users" AS "t1" %s JOIN "orders" AS "t2" ON "t1"."id" = "t2"."id"';
        $this->assertSql('SELECT "t1"."id" AS "id" ' . sprintf($join, 'INNER'), Sql::select('SELECT id FROM users u JOIN orders o USING (id)'));
        $this->assertSql('SELECT "t2"."id" AS "id" ' . sprintf($join, 'RIGHT'), Sql::select('SELECT id FROM users u RIGHT JOIN orders o USING (id)'));
        $this->assertSql('SELECT COALESCE("t1"."id", "t2"."id") AS "id" ' . sprintf($join, 'FULL'), Sql::select('SELECT id FROM users u FULL JOIN orders o USING (id)'));
        $this->assertSql(
            'SELECT "t1"."day" AS "day" FROM "users" AS "t1" LEFT JOIN "orders" AS "t2" ON ("t1"."id" = "t2"."id") AND ("t1"."day" = "t2"."day")',
            Sql::select('SELECT day FROM users u LEFT JOIN orders o USING (id, day)'),
        );
        // the merged column is one on the left of the next USING
        $this->assertSql(
            'SELECT "t1"."id" AS "id" ' . sprintf($join, 'INNER') . ' INNER JOIN "refunds" AS "t3" ON "t1"."id" = "t3"."id"',
            Sql::select('SELECT id FROM users u JOIN orders o USING (id) JOIN refunds r USING (id)'),
        );
        $this->assertSyntaxError('Column "id" is ambiguous', 'SELECT u.id FROM users u JOIN orders o ON o.user_id = u.id JOIN refunds r USING (id)');
        $this->assertSyntaxError('Column "total" is ambiguous', 'SELECT total FROM users u JOIN orders o USING (id)');
    }

    #[TestDox('A column without its source: of the only described table that has it, else ambiguous; from inside — of the query around')]
    public function testColumnsAlone(): void
    {
        $u = new Table('users', columns: ['id' => Column::integer(), 'name' => Column::text()]);
        $o = new Table('orders', columns: ['id' => Column::integer(), 'user_id' => Column::integer()]);
        $this->assertSql(
            'SELECT "t1"."name" AS "name" FROM "users" AS "t1" INNER JOIN "orders" AS "t2" ON "t2"."user_id" = "t1"."id"',
            Sql::select("SELECT name FROM {$u} u JOIN {$o} o ON user_id = u.id"),
        );
        $this->assertSql(
            'SELECT "t1"."id" AS "id", "t1"."name" AS "name", "t2"."user_id" AS "user_id" FROM "users" AS "t1" INNER JOIN "orders" AS "t2" ON "t1"."id" = "t2"."id"',
            Sql::select("SELECT * FROM {$u} u JOIN {$o} o USING (id)"),
        );
        $this->assertSyntaxError('Column "id" is ambiguous', "SELECT id FROM {$u} u JOIN {$o} o ON user_id = u.id");
        $this->assertSyntaxError('No source here has a column "total"', "SELECT total FROM {$u} u JOIN {$o} o USING (id)");
        $this->assertSyntaxError('nothing on the left has a column "user_id"', "SELECT name FROM {$u} u JOIN {$o} o USING (user_id)");
        $this->assertSyntaxError('the joined source has no column "name"', "SELECT name FROM {$u} u JOIN {$o} o USING (name)");
    }

    #[TestDox('A JOIN says its condition: ON, USING, or a subquery that reads the tables beside it')]
    public function testJoinCondition(): void
    {
        foreach (['JOIN', 'LEFT JOIN', 'FULL JOIN'] as $join) {
            $this->assertSyntaxError('JOIN without a condition', "SELECT u.name FROM users u {$join} orders o");
        }

        $this->assertSyntaxError('JOIN without a condition', 'SELECT u.name, x.total FROM users u JOIN (FROM orders o LIMIT 1) x');
        // tied to the query around, not to the table beside it
        $this->assertSyntaxError('JOIN without a condition', 'SELECT u.name FROM users u WHERE EXISTS (FROM orders o JOIN (FROM orders z WHERE z.user_id = u.id) y)');
        $this->assertSyntaxError('with a condition write JOIN … ON', 'SELECT u.name FROM users u CROSS JOIN orders o ON o.user_id = u.id');

        $cross = 'SELECT "t1"."name" AS "name" FROM "users" AS "t1" CROSS JOIN "orders" AS "t2"';
        $this->assertSql($cross, Sql::select('SELECT u.name FROM users u CROSS JOIN orders o'));
        $this->assertSql($cross, Sql::select('SELECT u.name FROM users u, orders o'));

        $users = new Table('users');
        $orders = new Table('orders');
        $linked = Sql::rows("FROM {$orders} WHERE {$orders}.user_id = {$users}.id");
        $joined = Sql::select("SELECT {$users}.name, {$orders}.total FROM {$users} JOIN {$linked}");
        self::assertStringContainsString('INNER JOIN', (new PostgresCompiler())->compile($joined)->sql);
        // the same condition when the subquery goes first
        $first = Sql::select("SELECT {$users}.name, {$orders}.total FROM {$linked} JOIN {$users}");
        self::assertCount(2, $first->query->getJoins());
        $tagged = new Table('users', columns: ['tags' => Column::array(Column::text())]);
        self::assertCount(2, Sql::select("SELECT t.v FROM {$tagged} u JOIN UNNEST(u.tags) AS t (v)")->query->getJoins());
    }

    /** @param list<int|float|string|bool|null> $params */
    private function assertSql(string $expected, Statement $statement, array $params = []): void
    {
        $compiled = (new PostgresCompiler())->compile($statement);
        self::assertSame(self::normalize($expected), self::normalize($compiled->sql));
        self::assertSame($params, $compiled->params);
    }

    private function assertCompilesLike(SelectQuery|InsertQuery|UpdateQuery|DeleteQuery $expected, Statement $actual): void
    {
        $compiler = new PostgresCompiler();
        $a = $compiler->compile($expected);
        $b = $compiler->compile($actual);
        self::assertEquals([$a->sql, $a->params], [$b->sql, $b->params]);
    }

    /** @param array<string, int|float|string|bool|null> $bindings */
    private function assertSyntaxError(string $message, string $sql, array $bindings = []): void
    {
        try {
            Sql::select($sql, $bindings); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
        } catch (SyntaxException $e) {
            self::assertStringContainsString($message, $e->getMessage());

            return;
        }

        self::fail('Expected a syntax error: ' . $message);
    }

    private static function normalize(string $sql): string
    {
        $sql = (string) preg_replace('/\s+/', ' ', trim($sql));

        return (string) preg_replace('/\s*([(),])\s*/', '$1', $sql);
    }

    #[TestDox('Hashes and uuids: one spelling, the bits of SHA2 are a number, UUIDV7 is written by the version')]
    public function testHashesAndUuids(): void
    {
        self::assertSame('SELECT uuidv7() AS "x"', (new \EugeneErg\Preparer\Compiler\PostgresCompiler(version: '18.0'))->compile(Sql::select('SELECT UUIDV7() AS x'))->sql);
        self::assertStringContainsString('clock_timestamp()', (new \EugeneErg\Preparer\Compiler\PostgresCompiler(version: '17.0'))->compile(Sql::select('SELECT UUIDV7() AS x'))->sql);

        foreach ([
            'SELECT sha256(s) AS x FROM t' => 'Write SHA2(x, 256)', 'SELECT sha(s) AS x FROM t' => 'Write SHA1(x)',
            'SELECT uuid() AS x' => 'Write GEN_RANDOM_UUID() or UUIDV7()', 'SELECT SHA2(s, 100) AS x FROM t' => 'not of 100',
            'SELECT SHA2(s, n) AS x FROM t' => 'written as a number', 'SELECT MD5(5) AS x' => 'MD5 is of a text',
        ] as $wrong => $message) {
            try {
                Sql::select($wrong);
                self::fail($wrong . ' was read.');
            } catch (\EugeneErg\Preparer\Syntax\SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }
}
