<?php

declare(strict_types=1);

namespace Tests\Placement;

use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Source\Union;
use PHPUnit\Framework\Attributes\TestDox;

/** Ambiguities we refuse to guess: docs/placement.md, §4. */
final class ErrorsTest extends PlacementTestCase
{
    #[TestDox('E1. The same source object twice in one tree (C15 without copy())')]
    public function testE1SourceUsedTwice(): void
    {
        $emp = new Table('employees');
        $q = new SelectQuery(['name' => $emp->getString('name')], (new Rows())->from($emp)->from($emp));

        $this->assertRefuses(PlacementError::SourceUsedTwice, $q);
    }

    #[TestDox('E2. A value of a source that is not in the query')]
    public function testE2SourceNotInQuery(): void
    {
        $users = new Table('users');
        $orders = new Table('orders');
        $q = new SelectQuery(['total' => $orders->getNumeric('total')], (new Rows())->from($users));

        $this->assertRefuses(PlacementError::SourceNotInQuery, $q);
    }

    #[TestDox('E3 / C6. Two branches refer to each other')]
    public function testE3DependencyCycle(): void
    {
        $ta = new Table('a');
        $tb = new Table('b');
        $a = (new Rows())->from($ta, $ta->getInteger('b_id')->equals($tb->getInteger('id')));
        $b = (new Rows())->from($tb, $tb->getInteger('a_id')->equals($ta->getInteger('id')));
        $q = new SelectQuery(['id' => $ta->getInteger('id')], (new Rows())->from($a)->from($b));

        $this->assertRefuses(PlacementError::DependencyCycle, $q);
    }

    #[TestDox('E4 / C11. An ungrouped value lifted through DISTINCT')]
    public function testE4LiftThroughDistinct(): void
    {
        $orders = new Table('orders');
        $d = (new Rows(distinct: true))->from($orders);
        $q = new SelectQuery(['total' => $orders->getNumeric('total')], (new Rows())->from($d));

        $this->assertRefuses(PlacementError::LiftThroughDistinctOrGroup, $q);
    }

    #[TestDox('E5 / C7. An ungrouped field next to an aggregate of its query')]
    public function testE5UngroupedNextToAggregate(): void
    {
        $orders = new Table('orders');
        $q = (new Rows())->from($orders);
        $q = new SelectQuery(['user' => $orders->getInteger('user_id'), 'cnt' => $q->count()], $q);

        $this->assertRefuses(PlacementError::UngroupedNextToAggregate, $q);
    }

    #[TestDox('E6 / C10. An aggregate used inside the query it counts')]
    public function testE6AggregateInsideOwnContext(): void
    {
        $orders = new Table('orders');
        $items = new Table('order_items');
        $q = (new Rows())->from($orders);
        $sub = (new Rows())->from($items)->where($q->count()->greater(1));
        $q = new SelectQuery(['id' => $orders->getInteger('id')], $q->from($sub));

        $this->assertRefuses(PlacementError::AggregateInsideOwnContext, $q);
    }

    #[TestDox('E6 / C10. An aggregate of an aggregate of the same query; of a query of groups it is taken')]
    public function testE6AggregateOfAggregate(): void
    {
        $orders = new Table('orders');
        $q = (new Rows())->from($orders)->groupBy($orders->getInteger('user_id'));
        $over = (new Rows())->from($q);

        $this->assertRefuses(PlacementError::AggregateInsideOwnContext, $q->select(['top' => $q->max($q->count())]));
        $this->assertCompiles(
            'SELECT MAX("t1"."c1") AS "top" FROM (SELECT COUNT(*) AS "c1" FROM "orders" AS "t2" GROUP BY "t2"."user_id") AS "t1"',
            [],
            $over->select(['top' => $over->max($q->count())]),
        );
    }

    #[TestDox('E8 / C13. No part of the union has the column')]
    public function testE8NoSuchUnionColumn(): void
    {
        $clients = new Table('clients');
        $partners = new Table('partners');
        $u = new Union(
            false,
            new SelectQuery(['name' => $clients->getString('name')], (new Rows())->from($clients)),
            new SelectQuery(['name' => $partners->getString('name')], (new Rows())->from($partners)),
        );
        $q = new SelectQuery(['phone' => $u->getString('phone')], (new Rows())->from($u));

        $this->assertRefuses(PlacementError::NoSuchUnionColumn, $q);
    }

    #[TestDox('E9 / C14. A part column of a distinct union')]
    public function testE9AutoColumnInDistinctUnion(): void
    {
        $clients = new Table('clients');
        $partners = new Table('partners');
        $u = new Union(
            true,
            new SelectQuery(['name' => $clients->getString('name')], (new Rows())->from($clients)),
            new SelectQuery(['name' => $partners->getString('name'), 'inn' => $partners->getString('inn')], (new Rows())->from($partners)),
        );
        $q = new SelectQuery(['inn' => $u->part(2)->getString('inn')], (new Rows())->from($u));

        $this->assertRefuses(PlacementError::AutoColumnInDistinctUnion, $q);
    }

    #[TestDox('Rows of Values: their keys in any order; one that lacks a key is refused by its name')]
    public function testKeysOfValues(): void
    {
        self::assertSame([['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']], (new Values(['id' => 1, 'name' => 'a'], ['name' => 'b', 'id' => 2]))->rows);

        $this->expectExceptionMessage('the row 2 has no name and note more');
        new Values(['id' => 1, 'name' => 'a'], ['id' => 2, 'note' => 'b']);
    }
}
