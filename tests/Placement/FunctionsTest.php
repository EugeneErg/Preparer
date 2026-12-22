<?php

declare(strict_types=1);

namespace Tests\Placement;

use DateTimeImmutable;
use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** IN, LIKE, BETWEEN, CASE, COALESCE, strings and dates — as objects and as strings, in both dialects. */
final class FunctionsTest extends TestCase
{
    #[TestDox('IN (list), NOT IN (subquery)')]
    public function testIn(): void
    {
        $users = new Table('users');
        $payments = new Table('payments');
        $payers = (new SelectQuery())->from($payments)->select(['user_id' => $payments->getInteger('user_id')]);
        $q = (new SelectQuery())->from($users)
            ->where($users->getInteger('id')->in(1, 2))
            ->where($users->getInteger('id')->in($payers)->not())
            ->select(['name' => $users->getString('name')]);

        $this->assertBoth(
            'SELECT "t1"."name" AS "name" FROM "users" AS "t1"
             WHERE "t1"."id" IN ($1, $2) AND NOT ("t1"."id" IN (SELECT "t3"."user_id" AS "user_id" FROM "payments" AS "t3"))',
            'SELECT `t1`.`name` AS `name` FROM `users` AS `t1`
             WHERE `t1`.`id` IN (?, ?) AND NOT (`t1`.`id` IN (SELECT `t3`.`user_id` AS `user_id` FROM `payments` AS `t3`))',
            [1, 2],
            $q,
        );

        [$users, $payments] = [new Table('users'), new Table('payments')];
        $this->assertSameAs($q, Sql::select("
            SELECT {$users}.name FROM {$users}
            WHERE {$users}.id IN (1, 2) AND {$users}.id NOT IN (SELECT {$payments}.user_id FROM {$payments})
        "));
    }

    #[TestDox('LIKE, LOWER, BETWEEN')]
    public function testLikeBetween(): void
    {
        $users = new Table('users');
        $orders = new Table('orders');
        $q = (new SelectQuery())->from($users)->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')))
            ->where($users->getString('name')->lower()->like('a%'))
            ->where($orders->getNumeric('total')->between(5, 8))
            ->select(['id' => $orders->getInteger('id')]);

        $this->assertBoth(
            'SELECT "t2"."id" AS "id" FROM "users" AS "t1" INNER JOIN "orders" AS "t2" ON "t2"."user_id" = "t1"."id"
             WHERE LOWER("t1"."name") LIKE $1 AND "t2"."total" BETWEEN $2 AND $3',
            'SELECT `t2`.`id` AS `id` FROM `users` AS `t1` INNER JOIN `orders` AS `t2` ON `t2`.`user_id` = `t1`.`id`
             WHERE LOWER(`t1`.`name`) LIKE ? AND `t2`.`total` BETWEEN ? AND ?',
            ['a%', 5, 8],
            $q,
        );

        [$users, $orders] = [new Table('users'), new Table('orders')];
        $this->assertSameAs($q, Sql::select("
            SELECT {$orders}.id FROM {$users} JOIN {$orders} ON {$orders}.user_id = {$users}.id
            WHERE LOWER({$users}.name) LIKE 'a%' AND {$orders}.total BETWEEN 5 AND 8
        "));
    }

    #[TestDox('CASE, COALESCE, concatenation, LENGTH')]
    public function testCaseAndStrings(): void
    {
        $orders = new Table('orders');
        $users = new Table('users');
        $q = (new SelectQuery())->from($orders)->from($users, $users->getInteger('id')->equals($orders->getInteger('user_id')))
            ->select([
                'size' => Sql::case()->when($orders->getNumeric('total')->greater(6), 'big')->else('small'),
                'who' => $users->getString('name')->concat('!'),
                'status' => $orders->getString('status')->coalesce('none'),
                'len' => $users->getString('name')->length(),
            ]);

        $this->assertBoth(
            'SELECT CASE WHEN "t1"."total" > $1 THEN $2 ELSE $3 END AS "size", "t2"."name" || $4 AS "who",
                    COALESCE("t1"."status", $5) AS "status", LENGTH("t2"."name") AS "len"
             FROM "orders" AS "t1" INNER JOIN "users" AS "t2" ON "t2"."id" = "t1"."user_id"',
            'SELECT CASE WHEN `t1`.`total` > ? THEN ? ELSE ? END AS `size`, CONCAT(`t2`.`name`, ?) AS `who`,
                    COALESCE(`t1`.`status`, ?) AS `status`, CHAR_LENGTH(`t2`.`name`) AS `len`
             FROM `orders` AS `t1` INNER JOIN `users` AS `t2` ON `t2`.`id` = `t1`.`user_id`',
            [6, 'big', 'small', '!', 'none'],
            $q,
        );

        [$orders, $users] = [new Table('orders'), new Table('users')];
        $this->assertSameAs($q, Sql::select("
            SELECT CASE WHEN {$orders}.total > 6 THEN 'big' ELSE 'small' END AS size,
                   {$users}.name || '!' AS who,
                   COALESCE({$orders}.status, 'none') AS status,
                   CHAR_LENGTH({$users}.name) AS len
            FROM {$orders} JOIN {$users} ON {$users}.id = {$orders}.user_id
        "));
    }

    #[TestDox('CASE x WHEN v THEN … is CASE WHEN x = v THEN …')]
    public function testSimpleCase(): void
    {
        $orders = new Table('orders');
        $this->assertBoth(
            'SELECT CASE WHEN "t1"."status" = $1 THEN $2 END AS "paid" FROM "orders" AS "t1"',
            'SELECT CASE WHEN `t1`.`status` = ? THEN ? END AS `paid` FROM `orders` AS `t1`',
            ['paid', 1],
            Sql::select("SELECT CASE {$orders}.status WHEN 'paid' THEN 1 END AS paid FROM {$orders}"),
        );
    }

    #[TestDox('Dates: parts as integers, NOW(), PHP dates as parameters')]
    public function testDates(): void
    {
        $events = new Table('events');
        $at = $events->getDateTime('at');
        $q = (new SelectQuery())->from($events)
            ->where($at->less(Sql::now()))
            ->where($at->greaterOrEquals(new DateTimeImmutable('2026-01-01')))
            ->select(['y' => $at->year(), 'm' => $at->month()]);

        $this->assertBoth(
            'SELECT CAST(FLOOR(EXTRACT(YEAR FROM "t1"."at")) AS integer) AS "y", CAST(FLOOR(EXTRACT(MONTH FROM "t1"."at")) AS integer) AS "m"
             FROM "events" AS "t1" WHERE "t1"."at" < NOW() AND "t1"."at" >= $1',
            'SELECT EXTRACT(YEAR FROM `t1`.`at`) AS `y`, EXTRACT(MONTH FROM `t1`.`at`) AS `m`
             FROM `events` AS `t1` WHERE `t1`.`at` < NOW() AND `t1`.`at` >= ?',
            ['2026-01-01 00:00:00'],
            $q,
        );

        $events = new Table('events');
        $q2 = new Sql();
        $from = new DateTimeImmutable('2026-01-01');
        $this->assertSameAs($q, Sql::select("
            SELECT EXTRACT(YEAR FROM {$events}.at) AS y, EXTRACT(MONTH FROM {$events}.at) AS m
            FROM {$events} WHERE {$events}.at < CURRENT_TIMESTAMP AND {$events->getDateTime('at')} >= {$q2($from)}
        "));
    }

    /** @param list<int|float|string|bool|null> $params */
    private function assertBoth(string $postgres, string $mysql, array $params, SelectQuery $query): void
    {
        foreach ([[$postgres, new PostgresCompiler()], [$mysql, new MySqlCompiler()]] as [$expected, $compiler]) {
            $compiled = $compiler->compile($query);
            self::assertSame(self::normalize($expected), self::normalize($compiled->sql));
            self::assertSame($params, $compiled->params);
        }
    }

    private function assertSameAs(SelectQuery $objects, SelectQuery $string): void
    {
        $a = (new PostgresCompiler())->compile($objects);
        $b = (new PostgresCompiler())->compile($string);
        self::assertSame([$a->sql, $a->params], [$b->sql, $b->params]);
    }

    private static function normalize(string $sql): string
    {
        $sql = (string) preg_replace('/\s+/', ' ', trim($sql));

        return (string) preg_replace('/\s*([(),])\s*/', '$1', $sql);
    }
}
