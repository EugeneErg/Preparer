<?php

declare(strict_types=1);

namespace Tests\Queries;

use Closure;
use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Source\Recursive;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Union;
use EugeneErg\Preparer\Sql;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** WITH, INTERSECT/EXCEPT, windows, upserts and locks as text in both dialects: docs/queries.md. */
final class QueriesTest extends TestCase
{
    #[TestDox('A query and its copy share one WITH entry; values of either are lifted through it; an aggregate of the copy is grouped by its ON')]
    public function testCte(): void
    {
        $this->assertBoth(
            'WITH "w1" AS NOT MATERIALIZED (SELECT "t6"."total" AS "c1", "t6"."status" AS "c2", "t6"."user_id" AS "c3" FROM "orders" AS "t6" WHERE "t6"."status" = $1) SELECT "t1"."name" AS "name", "t2"."c1" AS "paid", "t4"."c1" AS "again", "t4"."c2" AS "status", COALESCE("t7"."c1", 0) AS "n" FROM "users" AS "t1" INNER JOIN "w1" AS "t2" ON "t2"."c3" = "t1"."id" LEFT JOIN "w1" AS "t4" ON "t4"."c3" = "t1"."id" LEFT JOIN (SELECT COUNT(*) AS "c1", "t8"."user_id" AS "c2" FROM "orders" AS "t8" WHERE "t8"."status" = $2 GROUP BY "t8"."user_id") AS "t7" ON "t7"."c2" = "t1"."id"',
            'WITH `w1` AS (SELECT `t6`.`total` AS `c1`, `t6`.`status` AS `c2`, `t6`.`user_id` AS `c3` FROM `orders` AS `t6` WHERE `t6`.`status` = ?) SELECT `t1`.`name` AS `name`, `t2`.`c1` AS `paid`, `t4`.`c1` AS `again`, `t4`.`c2` AS `status`, COALESCE(`t7`.`c1`, 0) AS `n` FROM `users` AS `t1` INNER JOIN `w1` AS `t2` ON `t2`.`c3` = `t1`.`id` LEFT JOIN `w1` AS `t4` ON `t4`.`c3` = `t1`.`id` LEFT JOIN (SELECT COUNT(*) AS `c1`, `t8`.`user_id` AS `c2` FROM `orders` AS `t8` WHERE `t8`.`status` = ? GROUP BY `t8`.`user_id`) AS `t7` ON `t7`.`c2` = `t1`.`id`',
            ['paid', 'paid'],
            Cases::cte(...),
        );
    }

    #[TestDox('WITH RECURSIVE: the step columns by name in the anchor order, a bare value cast; MySQL puts WITH inside INSERT')]
    public function testRecursive(): void
    {
        $this->assertBoth(
            'WITH RECURSIVE "w1" ("id", "depth") AS (SELECT "t2"."id" AS "id", CAST($1 AS integer) AS "depth" FROM "staff" AS "t2" WHERE "t2"."boss_id" IS NULL UNION ALL SELECT "t3"."id" AS "id", "t4"."depth" + $2 AS "depth" FROM "staff" AS "t3" INNER JOIN "w1" AS "t4" ON "t3"."boss_id" = "t4"."id") INSERT INTO "levels" ("id", "depth") SELECT "t1"."id" AS "id", "t1"."depth" AS "depth" FROM "w1" AS "t1"',
            'INSERT INTO `levels` (`id`, `depth`) WITH RECURSIVE `w1` (`id`, `depth`) AS (SELECT `t2`.`id` AS `id`, CAST(? AS SIGNED) AS `depth` FROM `staff` AS `t2` WHERE `t2`.`boss_id` IS NULL UNION ALL SELECT `t3`.`id` AS `id`, `t4`.`depth` + ? AS `depth` FROM `staff` AS `t3` INNER JOIN `w1` AS `t4` ON `t3`.`boss_id` = `t4`.`id`) SELECT `t1`.`id` AS `id`, `t1`.`depth` AS `depth` FROM `w1` AS `t1`',
            [0, 1],
            Cases::recursive(...),
        );
    }

    #[TestDox('EXCEPT compares every column, each part in the first part order')]
    public function testExcept(): void
    {
        $this->assertBoth(
            'SELECT "t1"."x" AS "x" FROM (SELECT "t3"."x" AS "x", "t3"."y" AS "y" FROM "a" AS "t3" EXCEPT SELECT "t5"."x" AS "x", "t5"."y" AS "y" FROM "b" AS "t5") AS "t1"',
            'SELECT `t1`.`x` AS `x` FROM (SELECT `x`, `y` FROM (SELECT `t3`.`x` AS `x`, `t3`.`y` AS `y`, `t3`.`x` IS NULL AS `__n0`, `t3`.`y` IS NULL AS `__n1` FROM `a` AS `t3` EXCEPT SELECT `t5`.`x` AS `x`, `t5`.`y` AS `y`, `t5`.`x` IS NULL AS `__n0`, `t5`.`y` IS NULL AS `__n1` FROM `b` AS `t5`) AS `t6` LIMIT 18446744073709551615) AS `t1`',
            [],
            Cases::except(...),
        );
    }

    #[TestDox('A window is computed in its query and lifted out; filtering on it happens outside')]
    public function testWindow(): void
    {
        $this->assertBoth(
            'SELECT "t1"."c1" AS "id", "t1"."c2" AS "previous", "t1"."c3" AS "average" FROM (SELECT "t2"."id" AS "c1", LAG("t2"."total", 1, $1) OVER (PARTITION BY "t2"."user_id" ORDER BY "t2"."total" DESC) AS "c2", AVG("t2"."total") OVER (PARTITION BY "t2"."user_id" ORDER BY "t2"."total" DESC ROWS BETWEEN 2 PRECEDING AND CURRENT ROW) AS "c3", ROW_NUMBER() OVER (PARTITION BY "t2"."user_id" ORDER BY "t2"."total" DESC) AS "c4" FROM "orders" AS "t2") AS "t1" WHERE "t1"."c4" <= $2',
            'SELECT `t1`.`c1` AS `id`, `t1`.`c2` AS `previous`, `t1`.`c3` AS `average` FROM (SELECT `t2`.`id` AS `c1`, LAG(`t2`.`total`, 1, ?) OVER (PARTITION BY `t2`.`user_id` ORDER BY `t2`.`total` IS NULL DESC, `t2`.`total` DESC) AS `c2`, AVG(`t2`.`total` * 1.000000000000000000000000000000) OVER (PARTITION BY `t2`.`user_id` ORDER BY `t2`.`total` IS NULL DESC, `t2`.`total` DESC ROWS BETWEEN 2 PRECEDING AND CURRENT ROW) AS `c3`, ROW_NUMBER() OVER (PARTITION BY `t2`.`user_id` ORDER BY `t2`.`total` IS NULL DESC, `t2`.`total` DESC) AS `c4` FROM `orders` AS `t2`) AS `t1` WHERE `t1`.`c4` <= ?',
            [0, 3],
            Cases::window(...),
        );
    }

    #[TestDox('Upsert with a condition: ON CONFLICT … WHERE; MySQL: CASE per column, read-before-write order')]
    public function testUpsert(): void
    {
        $this->assertBoth(
            'INSERT INTO "users" ("email", "visits") VALUES ($1, $2) ON CONFLICT ("email") DO UPDATE SET "visits" = "users"."visits" + EXCLUDED."visits", "seen" = "users"."visits" WHERE "users"."visits" < $3',
            'INSERT INTO `users` (`email`, `visits`) VALUES (?, ?) AS `excluded` ON DUPLICATE KEY UPDATE `seen` = CASE WHEN `users`.`email` = `excluded`.`email` THEN CASE WHEN `users`.`visits` < ? THEN `users`.`visits` ELSE `users`.`seen` END WHEN UUID_TO_BIN(CONCAT(\'the row is there by another unique key, not by email\', LEFT(CONCAT_WS(\'\', `users`.`email`), 0))) IS NULL THEN NULL END, `visits` = CASE WHEN `users`.`visits` < ? THEN `users`.`visits` + `excluded`.`visits` ELSE `users`.`visits` END',
            ['a@b.c', 1, 100],
            Cases::upsert(...),
        );
    }

    #[TestDox('ON CONFLICT DO NOTHING; MySQL: a no-op update of the row found by the email, an error when it is found by another key')]
    public function testDoNothing(): void
    {
        $this->assertBoth(
            'INSERT INTO "users" ("email") VALUES ($1) ON CONFLICT ("email") DO NOTHING',
            'INSERT INTO `users` (`email`) VALUES (?) AS `excluded` ON DUPLICATE KEY UPDATE `email` = CASE WHEN `users`.`email` = `excluded`.`email` THEN `users`.`email` WHEN UUID_TO_BIN(CONCAT(\'the row is there by another unique key, not by email\', LEFT(CONCAT_WS(\'\', `users`.`email`), 0))) IS NULL THEN NULL END',
            ['a@b.c'],
            Cases::doNothing(...),
        );
    }

    #[TestDox('UPDATE reads the old row in both: MySQL gets the assignments reordered')]
    public function testUpdate(): void
    {
        $this->assertBoth(
            'UPDATE "users" AS "t1" SET "visits" = $1, "seen" = "t1"."visits"',
            'UPDATE `users` AS `t1` SET `seen` = `t1`.`visits`, `visits` = ?',
            [0],
            Cases::update(...),
        );
    }

    #[TestDox('FOR UPDATE OF one source, SKIP LOCKED')]
    public function testLock(): void
    {
        $this->assertBoth(
            'SELECT "t1"."id" AS "id" FROM "jobs" AS "t1" INNER JOIN "users" AS "t2" ON "t2"."id" = "t1"."user_id" WHERE "t1"."state" = $1 FOR UPDATE OF "t1" SKIP LOCKED',
            'SELECT `t1`.`id` AS `id` FROM `jobs` AS `t1` INNER JOIN `users` AS `t2` ON `t2`.`id` = `t1`.`user_id` WHERE `t1`.`state` = ? FOR UPDATE OF `t1` SKIP LOCKED',
            ['new'],
            Cases::lock(...),
        );
    }

    #[TestDox('Used once: a subquery as always; a copy of a query reading its outside: written in place, each with its own link')]
    public function testInPlace(): void
    {
        $postgres = new PostgresCompiler();
        self::assertSame(
            'SELECT "t1"."c1" AS "total" FROM (SELECT "t2"."total" AS "c1" FROM "orders" AS "t2" WHERE "t2"."status" = $1) AS "t1"',
            $postgres->compile(Cases::once())->sql,
        );
        self::assertSame(
            'SELECT "t2"."c1" AS "a", "t4"."c1" AS "b" FROM "users" AS "t1" '
                . 'INNER JOIN (SELECT "t3"."id" AS "c1", "t3"."user_id" AS "c2" FROM "orders" AS "t3") AS "t2" ON "t2"."c2" = "t1"."id" '
                . 'INNER JOIN (SELECT "t5"."id" AS "c1", "t5"."user_id" AS "c2" FROM "orders" AS "t5") AS "t4" ON "t4"."c2" = "t1"."id"',
            $postgres->compile(Cases::correlated())->sql,
        );
    }

    #[TestDox('copy() and reuse() of a random pick: computed twice in place, or once in WITH MATERIALIZED')]
    public function testRandomCopies(): void
    {
        $this->assertBoth('SELECT "t1"."c1" AS "a", "t3"."c1" AS "b" FROM (SELECT "t2"."id" AS "c1" FROM "prizes" AS "t2" ORDER BY random() LIMIT 1) AS "t1" CROSS JOIN (SELECT "t4"."id" AS "c1" FROM "prizes" AS "t4" ORDER BY random() LIMIT 1) AS "t3"', 'SELECT `t1`.`c1` AS `a`, `t3`.`c1` AS `b` FROM (SELECT `t2`.`id` AS `c1` FROM `prizes` AS `t2` ORDER BY RAND() LIMIT 1) AS `t1` CROSS JOIN (SELECT `t4`.`id` AS `c1` FROM `prizes` AS `t4` ORDER BY RAND() LIMIT 1) AS `t3`', [], static fn (): Statement => Cases::draw(false));
        $this->assertBoth('WITH "w1" AS MATERIALIZED (SELECT "t5"."id" AS "c1" FROM "prizes" AS "t5" ORDER BY random() LIMIT 1) SELECT "t1"."c1" AS "a", "t3"."c1" AS "b" FROM "w1" AS "t1" CROSS JOIN "w1" AS "t3"', 'WITH `w1` AS (SELECT `t5`.`id` AS `c1` FROM `prizes` AS `t5` ORDER BY RAND() LIMIT 1) SELECT `t1`.`c1` AS `a`, `t3`.`c1` AS `b` FROM `w1` AS `t1` CROSS JOIN `w1` AS `t3`', [], static fn (): Statement => Cases::draw(true));
    }

    #[TestDox('OLD of RETURNING: PostgreSQL from version 18; before it the rows are locked and read first, by a key')]
    public function testOld(): void
    {
        $t = Cases::users();
        $update = (new Rows())->from($t)->where($t->id->equals(1))->update($t, ['visits' => 5])->select(['was' => $t->old()->visits]);
        self::assertSame('UPDATE "users" AS "t1" SET "visits" = $1 WHERE "t1"."id" = $2 RETURNING old."visits" AS "was"', (new PostgresCompiler(version: '18.0'))->compile($update)->sql);
        self::assertSame(
            'UPDATE "users" AS "t1" SET "visits" = $1 FROM (WITH r AS MATERIALIZED (SELECT "t1"."email" AS "k1", "t1"."visits" AS "o1" FROM "users" AS "t1" WHERE "t1"."id" = $2 FOR UPDATE) SELECT * FROM r) AS "t2" WHERE "t1"."email" = "t2"."k1" RETURNING "t2"."o1" AS "was"',
            (new PostgresCompiler(version: '17.0'))->compile($update)->sql,
        );
        $upsert = (new Rows())->insert($t, ['email' => 'a'])->onConflictUpdate(['email'], ['visits' => 5])->select(['new' => $t->old()->id->isNull()]);
        self::assertStringEndsWith('RETURNING old."id" IS NULL AS "new"', (new PostgresCompiler(version: '18.0'))->compile($upsert)->sql);
        self::assertRefused(PlacementError::FeatureNotSupported, new PostgresCompiler(version: '17.0'), $upsert);

        $bare = new Table('users');
        self::assertRefused(PlacementError::FeatureNotSupported, new PostgresCompiler(version: '17.0'), (new Rows())->from($bare)->update($bare, ['visits' => 5])->select(['was' => $bare->old()->getInteger('visits')]));
        // of rows that are not changed, and not inserted
        self::assertRefused(PlacementError::SourceNotInQuery, new PostgresCompiler(), (new Rows())->from($t)->select(['was' => $t->old()->visits]));
        self::assertRefused(PlacementError::SourceNotInQuery, new PostgresCompiler(), (new Rows())->from($t)->update($t, ['visits' => $t->excluded()->visits]));
    }

    #[TestDox('MySQL before 8.0.31: EXCEPT by NOT EXISTS; before 8.0.19: VALUES(col) for the new row')]
    public function testOlderMySql(): void
    {
        self::assertSame('SELECT `t1`.`x` AS `x` FROM (SELECT DISTINCT `t6`.`x` AS `x`, `t6`.`y` AS `y` FROM (SELECT `t3`.`x` AS `x`, `t3`.`y` AS `y` FROM `a` AS `t3`) AS `t6` WHERE NOT EXISTS (SELECT 1 FROM (SELECT `t5`.`x` AS `x`, `t5`.`y` AS `y` FROM `b` AS `t5`) AS `t7` WHERE `t6`.`x` <=> `t7`.`x` AND `t6`.`y` <=> `t7`.`y`)) AS `t1`', (new MySqlCompiler('8.0.18'))->compile(Cases::except())->sql);
        self::assertSame('INSERT INTO `users` (`email`, `visits`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `seen` = CASE WHEN `users`.`email` = VALUES(`email`) THEN CASE WHEN `users`.`visits` < ? THEN `users`.`visits` ELSE `users`.`seen` END WHEN UUID_TO_BIN(CONCAT(\'the row is there by another unique key, not by email\', LEFT(CONCAT_WS(\'\', `users`.`email`), 0))) IS NULL THEN NULL END, `visits` = CASE WHEN `users`.`visits` < ? THEN `users`.`visits` + VALUES(`visits`) ELSE `users`.`visits` END', (new MySqlCompiler('8.0.18'))->compile(Cases::upsert())->sql);
        self::assertSame('INSERT INTO `users` (`email`) VALUES (?) ON DUPLICATE KEY UPDATE `email` = CASE WHEN `users`.`email` = VALUES(`email`) THEN `users`.`email` WHEN UUID_TO_BIN(CONCAT(\'the row is there by another unique key, not by email\', LEFT(CONCAT_WS(\'\', `users`.`email`), 0))) IS NULL THEN NULL END', (new MySqlCompiler('8.0.18'))->compile(Cases::doNothing())->sql);
    }

    #[TestDox('Refusals: E15, E17, E2 and the shapes that cannot be compared')]
    public function testRefusals(): void
    {
        $mysql = new MySqlCompiler('8.0.36');
        $old = new MySqlCompiler('8.0.30');
        $postgres = new PostgresCompiler();

        // MySQL has no unique index of some rows; the order of a key is found without one
        $users = Cases::users();
        self::assertRefused(PlacementError::FeatureNotSupported, $mysql, (new Rows())->insert($users, ['email' => 'a'])->onConflictDoNothing(['email'], among: $users->getInteger('visits')->greater(0)));
        // two columns reading each other: no order of MySQL's one-by-one assignments keeps the old values
        $unknown = new Table('users');
        self::assertRefused(PlacementError::FeatureNotSupported, $mysql, (new Rows())->from($unknown)->update($unknown, ['visits' => $unknown->getInteger('seen'), 'seen' => $unknown->getInteger('visits')]));
        // of a table with a key the new values are found first
        $users = Cases::users();
        self::assertStringContainsString('SET `t1`.`visits` = `__rows`.`__v0`, `t1`.`seen` = `__rows`.`__v1`', $mysql->compile((new Rows())->from($users)->update($users, ['visits' => $users->seen, 'seen' => $users->visits]))->sql);
        self::assertSame('UPDATE "users" AS "t1" SET "visits" = "t1"."seen", "seen" = "t1"."visits"', $postgres->compile((new Rows())->from($users)->update($users, ['visits' => $users->seen, 'seen' => $users->visits]))->sql);

        $a = new Table('a');
        $b = new Table('b');
        $all = Union::intersect(false, new SelectQuery(['x' => $a->getInteger('x')], (new Rows())->from($a)), new SelectQuery(['x' => $b->getInteger('x')], (new Rows())->from($b)));
        self::assertRefused(PlacementError::FeatureNotSupported, $old, new SelectQuery(['x' => $all->getInteger('x')], (new Rows())->from($all)));
        self::assertRefused(PlacementError::FeatureNotSupported, $mysql, new SelectQuery(['x' => $a->getInteger('x')], (new Rows())->from($a)->lock(LockMode::NoKeyUpdate)));

        // a window does not exist yet in the WHERE of its own query
        $orders = new Table('orders');
        $query = (new Rows())->from($orders);
        $query->where($query->window()->rowNumber()->equals(1));
        self::assertRefused(PlacementError::WindowInFilter, $postgres, new SelectQuery(['id' => $orders->getInteger('id')], $query));

        // a recursive query cannot see the query that reads it
        $users = new Table('users');
        $staff = new Table('staff');
        $tree = Recursive::of(
            new SelectQuery(['id' => $staff->getInteger('id')], (new Rows())->from($staff)->where($staff->getInteger('id')->equals($users->getInteger('boss')))),
            static fn (Recursive $t): SelectQuery => new SelectQuery(['id' => $t->getInteger('id')], (new Rows())->from($t)),
        );
        self::assertRefused(PlacementError::SourceNotInQuery, $postgres, new SelectQuery(['id' => $tree->getInteger('id')], (new Rows())->from($users)->from($tree)));

        // the order of a tree is for ORDER BY; the step knows neither it nor what is met again
        $x = static fn (Table|Recursive $t): array => ['id' => $t->getInteger('id')];
        $any = static fn (Rows $r): Rows => $r;
        $tree = static fn (\Closure $more): Recursive => Recursive::of(
            (new Rows())->from($staff)->select($x($staff)),
            static fn (Recursive $t): SelectQuery => $more((new Rows())->from($t), $t)->select($x($t)),
            cycle: ['id'],
        );
        $t = $tree($any);
        self::assertRefused(PlacementError::FeatureNotSupported, $postgres, (new Rows())->from($t)->select(['o' => $t->depthFirst('id')]));
        $t = $tree(static fn (Rows $r, Recursive $t): Rows => $r->where($t->looped()));
        self::assertRefused(PlacementError::FeatureNotSupported, $postgres, (new Rows())->from($t)->select(['id' => $t->getInteger('id')]));

        // two copies and not the query itself: whose orders?
        $orders = new Table('orders');
        $paid = (new Rows())->from($orders);
        self::assertRefused(PlacementError::AmbiguousCopy, $postgres, new SelectQuery(['t' => $orders->getNumeric('total')], (new Rows())->from($paid->copy())->from($paid->copy())));

        // the same rows of a random pick, read where WITH cannot be: per user (LATERAL)
        $orders = new Table('orders');
        $users = new Table('users');
        $pick = (new Rows(limit: 1))->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')))->orderBy(Sql::random());
        self::assertRefused(PlacementError::FeatureNotSupported, $postgres, new SelectQuery(['id' => $orders->getInteger('id')], (new Rows())->from($users)->from($pick)->from($pick->reuse())));
        // and not on a MySQL version where computing WITH once was not checked
        $prizes = new Table('prizes');
        $draw = (new Rows(limit: 1))->from($prizes)->orderBy(Sql::random());
        $again = $draw->reuse();
        self::assertRefused(PlacementError::FeatureNotSupported, new MySqlCompiler('8.0.36'), new SelectQuery(['a' => $prizes->getInteger('id'), 'b' => $again->of($prizes)->getInteger('id')], (new Rows())->from($draw)->from($again)));
        // an aggregate of a random subquery would count another evaluation
        $prizes = new Table('prizes');
        $some = (new Rows(limit: 2))->from($prizes);
        self::assertRefused(PlacementError::FeatureNotSupported, $postgres, new SelectQuery(['n' => $some->count()], (new Rows())->from(new Table('x'))->from($some)));

        // FOR UPDATE OF: only sources of the locking query's own from()
        $inner = new Table('inner');
        $sub = (new Rows())->from($inner);
        self::assertRefused(PlacementError::SourceNotInQuery, $postgres, new SelectQuery(['x' => $inner->getInteger('x')], (new Rows())->from($sub)->lock(LockMode::Update, of: $inner)));
    }

    #[TestDox('Shapes refused when built: recursive parts and compared parts select the same columns')]
    public function testShapes(): void
    {
        $a = new Table('a');
        $b = new Table('b');
        $x = static fn (Table $t): SelectQuery => new SelectQuery(['x' => $t->getInteger('x')], (new Rows())->from($t));
        $intersect = Union::intersect(true, $x($a), $x($b));

        foreach ([
            static fn () => Union::except(true, $x(new Table('c')), new SelectQuery(['y' => $b->getInteger('y')], (new Rows())->from($b))),
            static fn () => Recursive::of($x(new Table('d')), static fn (Recursive $c): SelectQuery => new SelectQuery(['y' => $c->getInteger('x')], (new Rows())->from($c))),
            static fn () => (new Rows())->from(new Table('e'))->copy()->of(new Table('elsewhere')),
            static fn () => $intersect->part(1),
            static fn () => $intersect->getString('nope'),
            static fn () => (new Rows())->window()->ntile(0),
            static fn () => Recursive::of($x(new Table('d')), static fn (Recursive $c): SelectQuery => (new Rows())->from($c)->select(['x' => $c->getInteger('x')]), cycle: ['y']),
            static fn () => Recursive::of($x(new Table('d')), static fn (Recursive $c): SelectQuery => (new Rows())->from($c)->select(['x' => $c->getInteger('x')]))->looped(),
            static fn () => Recursive::of($x(new Table('d')), static fn (Recursive $c): SelectQuery => (new Rows())->from($c)->select(['x' => $c->getInteger('x')]))->depthFirst(),
            static fn () => Recursive::of($x(new Table('d')), static fn (Recursive $c): SelectQuery => (new Rows())->from($c)->select(['x' => $c->getInteger('x')]), true)->breadthFirst('x'),
            static fn () => (new Rows())->window()->rows(1, -1),
        ] as $i => $build) {
            try {
                $build();
                self::fail('Built shape ' . $i . '.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[TestDox('String syntax: INTERSECT and EXCEPT; mixed, INTERSECT is first and the others go from left to right')]
    public function testSyntax(): void
    {
        $a = new Table('a');
        $b = new Table('b');
        self::assertSame(
            'SELECT "t1"."x" AS "x" FROM (SELECT "t3"."x" AS "x" FROM "a" AS "t3" INTERSECT ALL SELECT "t5"."x" AS "x" FROM "b" AS "t5") AS "t1"',
            (new PostgresCompiler())->compile(Sql::select("SELECT d.x FROM (SELECT {$a}.x FROM {$a} INTERSECT ALL SELECT {$b}.x FROM {$b}) AS d"))->sql,
        );

        $same = static fn (string $short, string $long): bool => (new PostgresCompiler())->compile(Sql::select($short))->sql === (new PostgresCompiler())->compile(Sql::select($long))->sql; // @phpstan-ignore preparer.sqlNotLiteral, preparer.sqlNotLiteral (the test passes strings through)
        self::assertTrue($same('SELECT x FROM a UNION SELECT x FROM b INTERSECT SELECT x FROM c', 'SELECT x FROM a UNION (SELECT x FROM b INTERSECT SELECT x FROM c)'));
        self::assertTrue($same('SELECT x FROM a EXCEPT SELECT x FROM b UNION SELECT x FROM c', '(SELECT x FROM a EXCEPT SELECT x FROM b) UNION SELECT x FROM c'));
        self::assertFalse($same('SELECT x FROM a EXCEPT SELECT x FROM b UNION SELECT x FROM c', 'SELECT x FROM a EXCEPT (SELECT x FROM b UNION SELECT x FROM c)'));
    }

    /**
     * @param list<int|float|string|bool|null> $params
     * @param Closure(): Statement $statement built anew for each dialect
     */
    private function assertBoth(string $postgres, string $mysql, array $params, Closure $statement): void
    {
        $compiled = (new PostgresCompiler())->compile($statement());
        self::assertSame($postgres, $compiled->sql);
        self::assertSame($params, $compiled->params);
        self::assertSame($mysql, (new MySqlCompiler('8.0.46'))->compile($statement())->sql);
    }

    private static function assertRefused(PlacementError $error, PostgresCompiler|MySqlCompiler $compiler, Statement $statement): void
    {
        try {
            $compiler->compile($statement);
        } catch (PlacementException $e) {
            self::assertSame($error, $e->error, $e->getMessage());

            return;
        }

        self::fail('Expected ' . $error->value . ', the statement compiled.');
    }
}
