<?php

declare(strict_types=1);

namespace Tests\Placement;

use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Query\DeleteQuery;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Query\UpdateQuery;
use EugeneErg\Preparer\Source\Table;
use PHPUnit\Framework\Attributes\TestDox;

/** EXISTS, INSERT, UPDATE, DELETE: docs/placement.md, §8. */
final class ModifyTest extends PlacementTestCase
{
    #[TestDox('S1. exists(): a subquery outside from() becomes EXISTS (…)')]
    public function testExists(): void
    {
        $users = new Table('users');
        $orders = new Table('orders');
        $ordersQ = (new Rows())->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')));
        $q = new SelectQuery(['name' => $users->getString('name')], (new Rows())->from($users)->where($ordersQ->exists()));

        $this->assertCompiles(
            'SELECT "t1"."name" AS "name" FROM "users" AS "t1"
             WHERE EXISTS (SELECT 1 FROM "orders" AS "t3" WHERE "t3"."user_id" = "t1"."id")',
            [],
            $q,
        );
    }

    #[TestDox('E12. A value of a subquery used only in exists()')]
    public function testValueFromExistsOnly(): void
    {
        $users = new Table('users');
        $orders = new Table('orders');
        $ordersQ = (new Rows())->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')));
        $q = new SelectQuery(['total' => $orders->getNumeric('total')], (new Rows())->from($users)->where($ordersQ->exists()));

        $this->assertRefuses(PlacementError::ValueFromFilter, $q);
    }

    #[TestDox('D1. INSERT … SELECT from a filtered subquery')]
    public function testInsertFromQuery(): void
    {
        $archive = new Table('dml_archive');
        $orders = new Table('dml_orders');
        $paid = (new Rows())->from($orders)->where($orders->getString('status')->equals('paid'));
        $insert = (new InsertQuery($archive, $paid))
            ->set(['id' => $orders->getInteger('id'), 'total' => $orders->getNumeric('total')]);

        $this->assertCompiles(
            'INSERT INTO "dml_archive" ("id", "total")
             SELECT "t1"."c1" AS "id", "t1"."c2" AS "total"
             FROM (SELECT "t2"."id" AS "c1", "t2"."total" AS "c2" FROM "dml_orders" AS "t2" WHERE "t2"."status" = $1) AS "t1"',
            ['paid'],
            $insert,
        );
    }

    #[TestDox('D2. INSERT of one row; RETURNING in PostgreSQL')]
    public function testInsertValues(): void
    {
        $users = new Table('dml_users');
        $insert = (new InsertQuery($users))->set(['id' => 4, 'name' => 'Dan'])->returning(['id' => $users->getInteger('id')]);

        $this->assertCompiles('INSERT INTO "dml_users" ("id", "name") VALUES ($1, $2) RETURNING "id" AS "id"', [4, 'Dan'], $insert);
    }

    #[TestDox('D3. UPDATE with an aggregate of a Correlate subquery: a scalar subquery per row')]
    public function testUpdateFromAggregate(): void
    {
        $users = new Table('dml_users');
        $orders = new Table('dml_orders');
        $ordersQ = (new Rows())->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')));
        $update = (new UpdateQuery($users))->from($ordersQ, joinType: JoinType::Correlate)->set(['orders_count' => $ordersQ->count()]);

        $this->assertCompiles(
            'UPDATE "dml_users" AS "t1"
             SET "orders_count" = (SELECT COUNT(*) FROM "dml_orders" AS "t3" WHERE "t3"."user_id" = "t1"."id")',
            [],
            $update,
        );
    }

    #[TestDox('D4. UPDATE with a value of a joined table: scalar subquery + EXISTS, like a join')]
    public function testUpdateFromJoinedTable(): void
    {
        $orders = new Table('dml_orders');
        $users = new Table('dml_users');
        $update = (new UpdateQuery($orders))
            ->from($users, $users->getInteger('id')->equals($orders->getInteger('user_id')))
            ->set(['user_name' => $users->getString('name')]);

        $this->assertCompiles(
            'UPDATE "dml_orders" AS "t1"
             SET "user_name" = (SELECT "t3"."name" FROM "dml_users" AS "t3" WHERE "t3"."id" = "t1"."user_id")
             WHERE EXISTS (SELECT 1 FROM "dml_users" AS "t3" WHERE "t3"."id" = "t1"."user_id")',
            [],
            $update,
        );
    }

    #[TestDox('D5. UPDATE filtered by a joined table: EXISTS only')]
    public function testUpdateFilteredByJoin(): void
    {
        $users = new Table('dml_users');
        $orders = new Table('dml_orders');
        $update = (new UpdateQuery($users))
            ->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')))
            ->where($orders->getString('status')->equals('paid'))
            ->set(['name' => 'vip']);

        $this->assertCompiles(
            'UPDATE "dml_users" AS "t1" SET "name" = $1
             WHERE EXISTS (SELECT 1 FROM "dml_orders" AS "t3" WHERE "t3"."user_id" = "t1"."id" AND "t3"."status" = $2)',
            ['vip', 'paid'],
            $update,
        );
    }

    #[TestDox('D6. DELETE by an aggregate: users without orders')]
    public function testDeleteByAggregate(): void
    {
        $users = new Table('dml_users');
        $orders = new Table('dml_orders');
        $ordersQ = (new Rows())->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')));
        $delete = (new DeleteQuery($users))->from($ordersQ, joinType: JoinType::Correlate)->where($ordersQ->count()->equals(0));

        $this->assertCompiles(
            'DELETE FROM "dml_users" AS "t1"
             WHERE (SELECT COUNT(*) FROM "dml_orders" AS "t3" WHERE "t3"."user_id" = "t1"."id") = $1',
            [0],
            $delete,
        );
    }

    #[TestDox('E11. RIGHT JOIN in UPDATE / DELETE; LEFT JOIN is taken')]
    public function testRightJoinInUpdate(): void
    {
        $users = new Table('dml_users');
        $orders = new Table('dml_orders');
        $update = (new UpdateQuery($users))
            ->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')), JoinType::Right)
            ->set(['name' => 'x']);

        $this->expectExceptionObject(new PlacementException(PlacementError::JoinTypeNotSupported, 'RIGHT JOIN in UPDATE/DELETE.'));
        (new \EugeneErg\Preparer\Compiler\PostgresCompiler())->compile($update);
    }

    #[TestDox('E13. RETURNING in MySQL; DELETE spelled for MySQL')]
    public function testMySql(): void
    {
        $users = new Table('dml_users');
        $delete = (new DeleteQuery($users))->where($users->getInteger('id')->equals(3));

        self::assertSame('DELETE `t1` FROM `dml_users` AS `t1` WHERE `t1`.`id` = ?', (new MySqlCompiler())->compile($delete)->sql);

        $this->expectExceptionObject(new PlacementException(PlacementError::ReturningNotSupported, 'RETURNING in one statement: run the query itself by fetchAll() of Connection.'));
        (new MySqlCompiler())->compile($delete->returning(['id' => $users->getInteger('id')]));
    }
}
