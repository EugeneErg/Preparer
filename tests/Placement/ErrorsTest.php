<?php

declare(strict_types=1);

namespace Tests\Placement;

use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Union;
use PHPUnit\Framework\Attributes\TestDox;

/** Ambiguities we refuse to guess: docs/placement.md, §4. */
final class ErrorsTest extends PlacementTestCase
{
    #[TestDox('E1. The same source object twice in one tree (C15 without copy())')]
    public function testE1SourceUsedTwice(): void
    {
        $emp = new Table('employees');
        $q = (new SelectQuery())->from($emp)->from($emp)->select(['name' => $emp->getString('name')]);

        $this->assertRefuses(PlacementError::SourceUsedTwice, $q);
    }

    #[TestDox('E2. A value of a source that is not in the query')]
    public function testE2SourceNotInQuery(): void
    {
        $users = new Table('users');
        $orders = new Table('orders');
        $q = (new SelectQuery())->from($users)->select(['total' => $orders->getNumeric('total')]);

        $this->assertRefuses(PlacementError::SourceNotInQuery, $q);
    }

    #[TestDox('E3 / C6. Two branches refer to each other')]
    public function testE3DependencyCycle(): void
    {
        $ta = new Table('a');
        $tb = new Table('b');
        $a = (new SelectQuery())->from($ta, $ta->getInteger('b_id')->equals($tb->getInteger('id')));
        $b = (new SelectQuery())->from($tb, $tb->getInteger('a_id')->equals($ta->getInteger('id')));
        $q = (new SelectQuery())->from($a)->from($b)->select(['id' => $ta->getInteger('id')]);

        $this->assertRefuses(PlacementError::DependencyCycle, $q);
    }

    #[TestDox('E4 / C11. An ungrouped value lifted through DISTINCT')]
    public function testE4LiftThroughDistinct(): void
    {
        $orders = new Table('orders');
        $d = (new SelectQuery(distinct: true))->from($orders)->select(['user' => $orders->getInteger('user_id')]);
        $q = (new SelectQuery())->from($d)->select(['total' => $orders->getNumeric('total')]);

        $this->assertRefuses(PlacementError::LiftThroughDistinctOrGroup, $q);
    }

    #[TestDox('E5 / C7. An ungrouped field next to an aggregate of its query')]
    public function testE5UngroupedNextToAggregate(): void
    {
        $orders = new Table('orders');
        $q = (new SelectQuery())->from($orders);
        $q->select(['user' => $orders->getInteger('user_id'), 'cnt' => $q->count()]);

        $this->assertRefuses(PlacementError::UngroupedNextToAggregate, $q);
    }

    #[TestDox('E6 / C10. An aggregate used inside the query it counts')]
    public function testE6AggregateInsideOwnContext(): void
    {
        $orders = new Table('orders');
        $items = new Table('order_items');
        $q = (new SelectQuery())->from($orders);
        $sub = (new SelectQuery())->from($items)->where($q->count()->greater(1));
        $q->from($sub)->select(['id' => $orders->getInteger('id')]);

        $this->assertRefuses(PlacementError::AggregateInsideOwnContext, $q);
    }

    #[TestDox('E8 / C13. No part of the union has the column')]
    public function testE8NoSuchUnionColumn(): void
    {
        $clients = new Table('clients');
        $partners = new Table('partners');
        $u = new Union(
            false,
            (new SelectQuery())->from($clients)->select(['name' => $clients->getString('name')]),
            (new SelectQuery())->from($partners)->select(['name' => $partners->getString('name')]),
        );
        $q = (new SelectQuery())->from($u)->select(['phone' => $u->getString('phone')]);

        $this->assertRefuses(PlacementError::NoSuchUnionColumn, $q);
    }

    #[TestDox('E9 / C14. A part column of a distinct union')]
    public function testE9AutoColumnInDistinctUnion(): void
    {
        $clients = new Table('clients');
        $partners = new Table('partners');
        $u = new Union(
            true,
            (new SelectQuery())->from($clients)->select(['name' => $clients->getString('name')]),
            (new SelectQuery())->from($partners)
                ->select(['name' => $partners->getString('name'), 'inn' => $partners->getString('inn')]),
        );
        $q = (new SelectQuery())->from($u)->select(['inn' => $u->part(2)->getString('inn')]);

        $this->assertRefuses(PlacementError::AutoColumnInDistinctUnion, $q);
    }

    #[TestDox('E10 / C8. A field of a Correlate subquery without limit: 1')]
    public function testE10CorrelateFieldWithoutLimitOne(): void
    {
        $users = new Table('users');
        $orders = new Table('orders');
        $ordersQ = (new SelectQuery())
            ->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')));
        $q = (new SelectQuery())->from($users)->from($ordersQ, joinType: JoinType::Correlate)
            ->select(['total' => $orders->getNumeric('total')]);

        $this->assertRefuses(PlacementError::CorrelateFieldWithoutLimitOne, $q);
    }
}
