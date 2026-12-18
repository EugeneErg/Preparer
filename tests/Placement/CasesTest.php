<?php

declare(strict_types=1);

namespace Tests\Placement;

use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Union;
use EugeneErg\Preparer\Source\Values;
use PHPUnit\Framework\Attributes\TestDox;

/** The cases of docs/placement.md, §5, one test each. */
final class CasesTest extends PlacementTestCase
{
    #[TestDox('C1. A field of a child subquery is lifted to the parent')]
    public function testC1LiftFromChild(): void
    {
        $orders = new Table('orders');
        $paid = (new SelectQuery())->from($orders)->where($orders->getString('status')->equals('paid'));
        $q = (new SelectQuery())->from($paid)->select(['id' => $orders->getInteger('id')]);

        $this->assertCompiles(
            'SELECT "t1"."c1" AS "id"
             FROM (SELECT "t2"."id" AS "c1" FROM "orders" AS "t2" WHERE "t2"."status" = $1) AS "t1"',
            ['paid'],
            $q,
        );
    }

    #[TestDox('C2. A field is lifted through two levels')]
    public function testC2LiftThroughTwoLevels(): void
    {
        $orders = new Table('orders');
        $inner = (new SelectQuery())->from($orders);
        $mid = (new SelectQuery())->from($inner);
        $q = (new SelectQuery())->from($mid)->select(['id' => $orders->getInteger('id')]);

        $this->assertCompiles(
            'SELECT "t1"."c1" AS "id"
             FROM (SELECT "t2"."c1" AS "c1" FROM (SELECT "t3"."id" AS "c1" FROM "orders" AS "t3") AS "t2") AS "t1"',
            [],
            $q,
        );
    }

    #[TestDox('C3. Correlation by equality is turned into a plain JOIN ... ON')]
    public function testC3DecorrelateEquality(): void
    {
        $users = new Table('users');
        $orders = new Table('orders');
        $ordersQ = (new SelectQuery())
            ->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')));
        $q = (new SelectQuery())->from($users)->from($ordersQ)
            ->select(['name' => $users->getString('name'), 'total' => $orders->getNumeric('total')]);

        $this->assertCompiles(
            'SELECT "t1"."name" AS "name", "t2"."c1" AS "total"
             FROM "users" AS "t1"
             INNER JOIN (SELECT "t3"."total" AS "c1", "t3"."user_id" AS "c2" FROM "orders" AS "t3") AS "t2"
                 ON "t2"."c2" = "t1"."id"',
            [],
            $q,
        );
    }

    #[TestDox('C4. Correlation with LIMIT stays correlated: LATERAL')]
    public function testC4LateralWithLimit(): void
    {
        $users = new Table('users');
        $orders = new Table('orders');
        $last = (new SelectQuery(limit: 1))
            ->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')))
            ->orderBy($orders->getString('created_at'), desc: true);
        $q = (new SelectQuery())->from($users)->from($last)
            ->select(['name' => $users->getString('name'), 'last' => $orders->getInteger('id')]);

        $this->assertCompiles(
            'SELECT "t1"."name" AS "name", "t2"."c1" AS "last"
             FROM "users" AS "t1"
             INNER JOIN LATERAL (
                 SELECT "t3"."id" AS "c1" FROM "orders" AS "t3"
                 WHERE "t3"."user_id" = "t1"."id"
                 ORDER BY "t3"."created_at" DESC LIMIT 1
             ) AS "t2" ON TRUE',
            [],
            $q,
        );
    }

    #[TestDox('C5. A reference to a sibling branch: the dependent branch goes after it')]
    public function testC5SiblingReference(): void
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

        $this->assertCompiles(
            'SELECT "t1"."name" AS "name", "t2"."c1" AS "product"
             FROM "users" AS "t1"
             INNER JOIN LATERAL (
                 SELECT "t5"."id" AS "c1" FROM "orders" AS "t5"
                 WHERE "t5"."user_id" = "t1"."id"
                 ORDER BY "t5"."created_at" DESC LIMIT 1
             ) AS "t4" ON TRUE
             INNER JOIN (SELECT "t3"."product_id" AS "c1", "t3"."order_id" AS "c2" FROM "order_items" AS "t3") AS "t2"
                 ON "t2"."c2" = "t4"."c1"',
            [],
            $q,
        );
    }

    #[TestDox('C7. An aggregate of the query itself; a condition on it goes to HAVING')]
    public function testC7OwnAggregateAndHaving(): void
    {
        $orders = new Table('orders');
        $q = (new SelectQuery())->from($orders)->groupBy($orders->getInteger('user_id'));
        $q->where($q->count()->greater(5))
            ->select(['user' => $orders->getInteger('user_id'), 'cnt' => $q->count()]);

        $this->assertCompiles(
            'SELECT "t1"."user_id" AS "user", COUNT(*) AS "cnt"
             FROM "orders" AS "t1"
             GROUP BY "t1"."user_id"
             HAVING COUNT(*) > $1',
            [5],
            $q,
        );
    }

    #[TestDox('C8. Aggregates of two Correlate subqueries do not multiply each other')]
    public function testC8CorrelateAggregates(): void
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

        $this->assertCompiles(
            'SELECT "t1"."name" AS "name", COALESCE("t2"."c1", 0) AS "orders", COALESCE("t4"."c1", 0) AS "payments"
             FROM "users" AS "t1"
             LEFT JOIN (SELECT COUNT(*) AS "c1", "t3"."user_id" AS "c2" FROM "orders" AS "t3" GROUP BY "t3"."user_id") AS "t2"
                 ON "t2"."c2" = "t1"."id"
             LEFT JOIN (SELECT COUNT(*) AS "c1", "t5"."user_id" AS "c2" FROM "payments" AS "t5" GROUP BY "t5"."user_id") AS "t4"
                 ON "t4"."c2" = "t1"."id"',
            [],
            $q,
        );
    }

    #[TestDox('C9. An aggregate of a subquery joined normally: rows multiply, the count is per parent row')]
    public function testC9AggregateOfJoinedSubquery(): void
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

        $this->assertCompiles(
            'SELECT "t1"."name" AS "name", "t2"."c1" AS "total", "t4"."c1" AS "cnt"
             FROM "users" AS "t1"
             INNER JOIN (SELECT "t3"."total" AS "c1", "t3"."user_id" AS "c2" FROM "orders" AS "t3") AS "t2"
                 ON "t2"."c2" = "t1"."id"
             INNER JOIN (SELECT COUNT(*) AS "c1", "t5"."user_id" AS "c2" FROM "orders" AS "t5" GROUP BY "t5"."user_id") AS "t4"
                 ON "t4"."c2" = "t1"."id"',
            [],
            $q,
        );
    }

    #[TestDox('C11. A grouped value may be lifted through DISTINCT; the existing column is reused')]
    public function testC11LiftGroupedThroughDistinct(): void
    {
        $orders = new Table('orders');
        $d = (new SelectQuery(distinct: true))->from($orders)->select(['user' => $orders->getInteger('user_id')]);
        $q = (new SelectQuery())->from($d)->select(['user' => $orders->getInteger('user_id')]);

        $this->assertCompiles(
            'SELECT "t1"."user" AS "user"
             FROM (SELECT DISTINCT "t2"."user_id" AS "user" FROM "orders" AS "t2") AS "t1"',
            [],
            $q,
        );
    }

    #[TestDox('C12. An array as a source; the first row carries the column types')]
    public function testC12Values(): void
    {
        $v = new Values(['id' => 1, 'is_new' => false], ['id' => 2, 'is_new' => true]);
        $q = (new SelectQuery())->from($v)->where($v->getBoolean('is_new'))->select(['id' => $v->getInteger('id')]);

        $this->assertCompiles(
            'SELECT "t1"."id" AS "id"
             FROM (VALUES (CAST($1 AS integer), CAST($2 AS boolean)), ($3, $4)) AS "t1" ("id", "is_new")
             WHERE "t1"."is_new"',
            [1, false, 2, true],
            $q,
        );
    }

    #[TestDox('C13. A column of the whole union is NULL in the parts that do not select it')]
    public function testC13UnionNullFill(): void
    {
        $clients = new Table('clients');
        $partners = new Table('partners');
        $cq = (new SelectQuery())->from($clients)
            ->select(['name' => $clients->getString('name'), 'email' => $clients->getString('email')]);
        $pq = (new SelectQuery())->from($partners)->select(['name' => $partners->getString('name')]);
        $u = new Union(false, $cq, $pq);
        $q = (new SelectQuery())->from($u)->select(['name' => $u->getString('name'), 'email' => $u->getString('email')]);

        $this->assertCompiles(
            'SELECT "t1"."name" AS "name", "t1"."email" AS "email"
             FROM (
                 SELECT "t3"."name" AS "name", "t3"."email" AS "email" FROM "clients" AS "t3"
                 UNION ALL
                 SELECT "t5"."name" AS "name", CAST(NULL AS text) AS "email" FROM "partners" AS "t5"
             ) AS "t1"',
            [],
            $q,
        );
    }

    #[TestDox('C14. A column of one union part: a part key and CASE outside')]
    public function testC14UnionPart(): void
    {
        $clients = new Table('clients');
        $partners = new Table('partners');
        $cq = (new SelectQuery())->from($clients)->select(['name' => $clients->getString('name')]);
        $pq = (new SelectQuery())->from($partners)
            ->select(['name' => $partners->getString('name'), 'inn' => $partners->getString('inn')]);
        $u = new Union(false, $cq, $pq);
        $q = (new SelectQuery())->from($u)
            ->select(['name' => $u->getString('name'), 'partner_inn' => $u->part(2)->getString('inn')]);

        $this->assertCompiles(
            'SELECT "t1"."name" AS "name", CASE WHEN "t1"."k" = 2 THEN "t1"."inn" END AS "partner_inn"
             FROM (
                 SELECT 1 AS "k", "t3"."name" AS "name", CAST(NULL AS text) AS "inn" FROM "clients" AS "t3"
                 UNION ALL
                 SELECT 2 AS "k", "t5"."name" AS "name", "t5"."inn" AS "inn" FROM "partners" AS "t5"
             ) AS "t1"',
            [],
            $q,
        );
    }

    #[TestDox('C15. Self-join through copy()')]
    public function testC15SelfJoin(): void
    {
        $emp = new Table('employees');
        $boss = $emp->copy();
        $q = (new SelectQuery())->from($emp)
            ->from($boss, $boss->getInteger('id')->equals($emp->getInteger('boss_id')))
            ->select(['name' => $emp->getString('name'), 'boss' => $boss->getString('name')]);

        $this->assertCompiles(
            'SELECT "t1"."name" AS "name", "t2"."name" AS "boss"
             FROM "employees" AS "t1"
             INNER JOIN "employees" AS "t2" ON "t2"."id" = "t1"."boss_id"',
            [],
            $q,
        );
    }

    #[TestDox('C16. SUM / MAX of a Correlate subquery: NULL over no rows, no COALESCE')]
    public function testC16OtherAggregates(): void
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

        $this->assertCompiles(
            'SELECT "t1"."name" AS "name", "t2"."c1" AS "total", "t2"."c2" AS "last"
             FROM "users" AS "t1"
             LEFT JOIN (
                 SELECT SUM("t3"."total") AS "c1", MAX("t3"."created_at") AS "c2", "t3"."user_id" AS "c3"
                 FROM "orders" AS "t3" GROUP BY "t3"."user_id"
             ) AS "t2" ON "t2"."c3" = "t1"."id"',
            [],
            $q,
        );
    }

    #[TestDox('C17. Nested aggregates: a sum over orders of the item count of each order')]
    public function testC17NestedAggregates(): void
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

        $this->assertCompiles(
            'SELECT "t1"."name" AS "name", "t2"."c1" AS "items"
             FROM "users" AS "t1"
             LEFT JOIN (
                 SELECT SUM(COALESCE("t4"."c1", 0)) AS "c1", "t3"."user_id" AS "c2"
                 FROM "orders" AS "t3"
                 LEFT JOIN (
                     SELECT COUNT(*) AS "c1", "t5"."order_id" AS "c2"
                     FROM "order_items" AS "t5" GROUP BY "t5"."order_id"
                 ) AS "t4" ON "t4"."c2" = "t3"."id"
                 GROUP BY "t3"."user_id"
             ) AS "t2" ON "t2"."c2" = "t1"."id"',
            [],
            $q,
        );
    }

    #[TestDox('C18. An aggregate of a deeper subquery is lifted per row of its parent')]
    public function testC18DeeperAggregate(): void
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

        $this->assertCompiles(
            'SELECT "t1"."name" AS "name", "t2"."c1" AS "total", "t2"."c2" AS "items"
             FROM "users" AS "t1"
             INNER JOIN (
                 SELECT "t3"."total" AS "c1", COALESCE("t4"."c1", 0) AS "c2", "t3"."user_id" AS "c3"
                 FROM "orders" AS "t3"
                 LEFT JOIN (
                     SELECT COUNT(*) AS "c1", "t5"."order_id" AS "c2"
                     FROM "order_items" AS "t5" GROUP BY "t5"."order_id"
                 ) AS "t4" ON "t4"."c2" = "t3"."id"
             ) AS "t2" ON "t2"."c3" = "t1"."id"',
            [],
            $q,
        );
    }

    #[TestDox('C19. A field of a Correlate subquery without limit: 1 is a scalar subquery; the database checks uniqueness')]
    public function testC19CorrelateFieldIsScalar(): void
    {
        $emp = new Table('employees');
        $boss = $emp->copy();
        $bossQ = (new SelectQuery())->from($boss, $boss->getInteger('id')->equals($emp->getInteger('boss_id')));
        $q = (new SelectQuery())->from($emp)->from($bossQ, joinType: JoinType::Correlate)
            ->select(['name' => $emp->getString('name'), 'boss' => $boss->getString('name')]);

        $this->assertCompiles(
            'SELECT "t1"."name" AS "name",
                    (SELECT "t3"."name" FROM "employees" AS "t3" WHERE "t3"."id" = "t1"."boss_id") AS "boss"
             FROM "employees" AS "t1"',
            [],
            $q,
        );
    }

    #[TestDox('C20. Correlate straight on a table: no wrapping subquery needed')]
    public function testC20CorrelateTable(): void
    {
        $emp = new Table('employees');
        $boss = $emp->copy();
        $q = (new SelectQuery())->from($emp)
            ->from($boss, $boss->getInteger('id')->equals($emp->getInteger('boss_id')), JoinType::Correlate)
            ->select(['name' => $emp->getString('name'), 'boss' => $boss->getString('name')]);

        $this->assertCompiles(
            'SELECT "t1"."name" AS "name",
                    (SELECT "t3"."name" FROM "employees" AS "t3" WHERE "t3"."id" = "t1"."boss_id") AS "boss"
             FROM "employees" AS "t1"',
            [],
            $q,
        );
    }
}
