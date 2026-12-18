<?php

declare(strict_types=1);

namespace Tests\Queries;

use Closure;
use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Query\UpdateQuery;
use EugeneErg\Preparer\Source\Cte;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Union;
use EugeneErg\Preparer\Sql;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** WITH, INTERSECT/EXCEPT, windows, upserts and locks as text in both dialects: docs/queries.md. */
final class QueriesTest extends TestCase
{
    #[TestDox('WITH: one entry, read twice through copy(); its body is a query of its own')]
    public function testCte(): void
    {
        $this->assertBoth(
            'WITH "w1" AS (SELECT "t4"."user_id" AS "user_id", "t4"."total" AS "total" FROM "orders" AS "t4" WHERE "t4"."status" = $1) SELECT "t1"."name" AS "name", "t2"."total" AS "total" FROM "users" AS "t1" INNER JOIN "w1" AS "t2" ON "t2"."user_id" = "t1"."id" LEFT JOIN "w1" AS "t3" ON "t3"."user_id" = "t1"."id"',
            'WITH `w1` AS (SELECT `t4`.`user_id` AS `user_id`, `t4`.`total` AS `total` FROM `orders` AS `t4` WHERE `t4`.`status` = ?) SELECT `t1`.`name` AS `name`, `t2`.`total` AS `total` FROM `users` AS `t1` INNER JOIN `w1` AS `t2` ON `t2`.`user_id` = `t1`.`id` LEFT JOIN `w1` AS `t3` ON `t3`.`user_id` = `t1`.`id`',
            ['paid'],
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
            'SELECT `t1`.`x` AS `x` FROM (SELECT `t3`.`x` AS `x`, `t3`.`y` AS `y` FROM `a` AS `t3` EXCEPT SELECT `t5`.`x` AS `x`, `t5`.`y` AS `y` FROM `b` AS `t5`) AS `t1`',
            [],
            Cases::except(...),
        );
    }

    #[TestDox('A window is computed in its query and lifted out; filtering on it happens outside')]
    public function testWindow(): void
    {
        $this->assertBoth(
            'SELECT "t1"."id" AS "id", "t1"."c1" AS "previous", "t1"."c2" AS "average" FROM (SELECT "t2"."id" AS "id", LAG("t2"."total", 1, $1) OVER (PARTITION BY "t2"."user_id" ORDER BY "t2"."total" DESC) AS "c1", AVG("t2"."total") OVER (PARTITION BY "t2"."user_id" ORDER BY "t2"."total" DESC ROWS BETWEEN 2 PRECEDING AND CURRENT ROW) AS "c2", ROW_NUMBER() OVER (PARTITION BY "t2"."user_id" ORDER BY "t2"."total" DESC) AS "c3" FROM "orders" AS "t2") AS "t1" WHERE "t1"."c3" <= $2',
            'SELECT `t1`.`id` AS `id`, `t1`.`c1` AS `previous`, `t1`.`c2` AS `average` FROM (SELECT `t2`.`id` AS `id`, LAG(`t2`.`total`, 1, ?) OVER (PARTITION BY `t2`.`user_id` ORDER BY `t2`.`total` DESC) AS `c1`, AVG(`t2`.`total`) OVER (PARTITION BY `t2`.`user_id` ORDER BY `t2`.`total` DESC ROWS BETWEEN 2 PRECEDING AND CURRENT ROW) AS `c2`, ROW_NUMBER() OVER (PARTITION BY `t2`.`user_id` ORDER BY `t2`.`total` DESC) AS `c3` FROM `orders` AS `t2`) AS `t1` WHERE `t1`.`c3` <= ?',
            [0, 3],
            Cases::window(...),
        );
    }

    #[TestDox('Upsert with a condition: ON CONFLICT … WHERE; MySQL: CASE per column, read-before-write order')]
    public function testUpsert(): void
    {
        $this->assertBoth(
            'INSERT INTO "users" ("email", "visits") VALUES ($1, $2) ON CONFLICT ("email") DO UPDATE SET "visits" = "users"."visits" + EXCLUDED."visits", "seen" = "users"."visits" WHERE "users"."visits" < $3',
            'INSERT INTO `users` (`email`, `visits`) VALUES (?, ?) AS `excluded` ON DUPLICATE KEY UPDATE `seen` = CASE WHEN `users`.`visits` < ? THEN `users`.`visits` ELSE `users`.`seen` END, `visits` = CASE WHEN `users`.`visits` < ? THEN `users`.`visits` + `excluded`.`visits` ELSE `users`.`visits` END',
            ['a@b.c', 1, 100],
            Cases::upsert(...),
        );
    }

    #[TestDox('ON CONFLICT DO NOTHING; MySQL: a no-op update, only because email is the only key a new row can break')]
    public function testDoNothing(): void
    {
        $this->assertBoth(
            'INSERT INTO "users" ("email") VALUES ($1) ON CONFLICT ("email") DO NOTHING',
            'INSERT INTO `users` (`email`) VALUES (?) AS `excluded` ON DUPLICATE KEY UPDATE `users`.`email` = `users`.`email`',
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

    #[TestDox('MySQL before 8.0.31: EXCEPT by NOT EXISTS; before 8.0.19: VALUES(col) for the new row')]
    public function testOlderMySql(): void
    {
        self::assertSame('SELECT `t1`.`x` AS `x` FROM (SELECT DISTINCT `t6`.`x` AS `x`, `t6`.`y` AS `y` FROM (SELECT `t3`.`x` AS `x`, `t3`.`y` AS `y` FROM `a` AS `t3`) AS `t6` WHERE NOT EXISTS (SELECT 1 FROM (SELECT `t5`.`x` AS `x`, `t5`.`y` AS `y` FROM `b` AS `t5`) AS `t7` WHERE `t6`.`x` <=> `t7`.`x` AND `t6`.`y` <=> `t7`.`y`)) AS `t1`', (new MySqlCompiler('8.0.18'))->compile(Cases::except())->sql);
        self::assertSame('INSERT INTO `users` (`email`, `visits`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `seen` = CASE WHEN `users`.`visits` < ? THEN `users`.`visits` ELSE `users`.`seen` END, `visits` = CASE WHEN `users`.`visits` < ? THEN `users`.`visits` + VALUES(`visits`) ELSE `users`.`visits` END', (new MySqlCompiler('8.0.18'))->compile(Cases::upsert())->sql);
        self::assertSame('INSERT INTO `users` (`email`) VALUES (?) ON DUPLICATE KEY UPDATE `users`.`email` = `users`.`email`', (new MySqlCompiler('8.0.18'))->compile(Cases::doNothing())->sql);
    }

    #[TestDox('Refusals: E15, E17, E2 and the shapes that cannot be compared')]
    public function testRefusals(): void
    {
        $mysql = new MySqlCompiler('8.0.36');
        $old = new MySqlCompiler('8.0.30');
        $postgres = new PostgresCompiler();

        // MySQL reacts to any unique key: with the id inserted, the email is not the only one
        $users = Cases::users();
        self::assertRefused(PlacementError::FeatureNotSupported, $mysql, (new InsertQuery($users))->set(['id' => 1, 'email' => 'a'])->onConflictDoNothing('email'));
        self::assertRefused(PlacementError::FeatureNotSupported, $mysql, (new InsertQuery(new Table('t')))->set(['a' => 1])->onConflictDoNothing('a'));
        // two columns reading each other: no order of MySQL's one-by-one assignments keeps the old values
        $users = Cases::users();
        self::assertRefused(PlacementError::FeatureNotSupported, $mysql, (new UpdateQuery($users))->set(['visits' => $users->seen, 'seen' => $users->visits]));
        self::assertSame('UPDATE "users" AS "t1" SET "visits" = "t1"."seen", "seen" = "t1"."visits"', $postgres->compile((new UpdateQuery($users))->set(['visits' => $users->seen, 'seen' => $users->visits]))->sql);

        $a = new Table('a');
        $b = new Table('b');
        $all = Union::intersect(false, (new SelectQuery())->from($a)->select(['x' => $a->getInteger('x')]), (new SelectQuery())->from($b)->select(['x' => $b->getInteger('x')]));
        self::assertRefused(PlacementError::FeatureNotSupported, $old, (new SelectQuery())->from($all)->select(['x' => $all->getInteger('x')]));
        self::assertRefused(PlacementError::FeatureNotSupported, $mysql, (new SelectQuery())->from($a)->select(['x' => $a->getInteger('x')])->lock(LockMode::NoKeyUpdate));

        // a window does not exist yet in the WHERE of its own query
        $orders = new Table('orders');
        $query = (new SelectQuery())->from($orders)->select(['id' => $orders->getInteger('id')]);
        $query->where($query->window()->rowNumber()->equals(1));
        self::assertRefused(PlacementError::WindowInFilter, $postgres, $query);

        // the body of a CTE cannot see the query that reads it
        $users = new Table('users');
        $orders = new Table('orders');
        $mine = Cte::of((new SelectQuery())->from($orders)->where($orders->getInteger('user_id')->equals($users->getInteger('id')))->select(['id' => $orders->getInteger('id')]));
        self::assertRefused(PlacementError::SourceNotInQuery, $postgres, (new SelectQuery())->from($users)->from($mine)->select(['id' => $mine->id]));

        // FOR UPDATE OF: only sources of the locking query's own from()
        $inner = new Table('inner');
        $sub = (new SelectQuery())->from($inner);
        self::assertRefused(PlacementError::SourceNotInQuery, $postgres, (new SelectQuery())->from($sub)->select(['x' => $inner->getInteger('x')])->lock(LockMode::Update, of: $inner));
    }

    #[TestDox('Shapes refused when built: recursive parts and compared parts select the same columns')]
    public function testShapes(): void
    {
        $a = new Table('a');
        $b = new Table('b');
        $x = static fn (Table $t): SelectQuery => (new SelectQuery())->from($t)->select(['x' => $t->getInteger('x')]);
        $intersect = Union::intersect(true, $x($a), $x($b));

        foreach ([
            static fn () => Union::except(true, $x(new Table('c')), (new SelectQuery())->from($b)->select(['y' => $b->getInteger('y')])),
            static fn () => Cte::recursive($x(new Table('d')), static fn (Cte $c): SelectQuery => (new SelectQuery())->from($c)->select(['y' => $c->x])),
            static fn () => $intersect->part(1),
            static fn () => $intersect->getString('nope'),
            static fn () => (new SelectQuery())->window()->ntile(0),
            static fn () => (new SelectQuery())->window()->rows(1, -1),
        ] as $i => $build) {
            try {
                $build();
                self::fail('Built shape ' . $i . '.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[TestDox('String syntax: INTERSECT and EXCEPT; mixing them with UNION needs a subquery')]
    public function testSyntax(): void
    {
        $a = new Table('a');
        $b = new Table('b');
        self::assertSame(
            'SELECT "t1"."x" AS "x" FROM (SELECT "t3"."x" AS "x" FROM "a" AS "t3" INTERSECT ALL SELECT "t5"."x" AS "x" FROM "b" AS "t5") AS "t1"',
            (new PostgresCompiler())->compile(Sql::select("SELECT d.x FROM (SELECT {$a}.x FROM {$a} INTERSECT ALL SELECT {$b}.x FROM {$b}) AS d"))->sql,
        );

        $this->expectExceptionMessage('EXCEPT and UNION are mixed');
        Sql::select("SELECT d.x FROM (SELECT {$a}.x FROM {$a} EXCEPT SELECT x FROM b UNION SELECT x FROM c) AS d");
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
        self::assertSame($mysql, (new MySqlCompiler('8.0.36'))->compile($statement())->sql);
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
