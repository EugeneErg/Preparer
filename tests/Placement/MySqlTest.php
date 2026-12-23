<?php

declare(strict_types=1);

namespace Tests\Placement;

use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\Selection;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Values;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** What MySQL spells or allows differently. Placement itself is the same as for PostgreSQL. */
final class MySqlTest extends TestCase
{
    #[TestDox('Backticks and "?" placeholders (C1)')]
    public function testSpelling(): void
    {
        $orders = new Table('orders');
        $paid = (new SelectQuery())->from($orders)->where($orders->getString('status')->equals('paid'));
        $q = (new SelectQuery())->from($paid)->select(['id' => $orders->getInteger('id')]);
        $compiled = (new MySqlCompiler())->compile($q);

        self::assertSame(
            'SELECT `t1`.`c1` AS `id` FROM (SELECT `t2`.`id` AS `c1` FROM `orders` AS `t2` WHERE `t2`.`status` = ?) AS `t1`',
            $compiled->sql,
        );
        self::assertSame(['paid'], $compiled->params);
    }

    #[TestDox('VALUES ROW(…) from 8.0.19, UNION ALL below (C12)')]
    public function testValuesByVersion(): void
    {
        $q = $this->valuesQuery();

        self::assertSame(
            'SELECT `t1`.`id` AS `id` FROM (VALUES ROW(CAST(? AS SIGNED), CAST(? AS SIGNED)), ROW(?, ?)) AS `t1` (`id`, `is_new`) WHERE `t1`.`is_new`',
            (new MySqlCompiler('8.0.19'))->compile($q)->sql,
        );
        self::assertSame(
            'SELECT `t1`.`id` AS `id` FROM (SELECT CAST(? AS SIGNED) AS `id`, CAST(? AS SIGNED) AS `is_new` UNION ALL SELECT ?, ?) AS `t1` WHERE `t1`.`is_new`',
            (new MySqlCompiler('8.0.18'))->compile($this->valuesQuery())->sql,
        );
    }

    #[TestDox('E7. LATERAL is needed but the server is older than 8.0.14 (C4)')]
    public function testNoLateralBefore8014(): void
    {
        $users = new Table('users');
        $orders = new Table('orders');
        $last = (new SelectQuery(limit: 1))
            ->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')))
            ->orderBy($orders->getString('created_at'), desc: true);
        $q = (new SelectQuery())->from($users)->from($last)->select(['last' => $orders->getInteger('id')]);

        $this->assertRefuses(PlacementError::LateralNotSupported, $q, new MySqlCompiler('8.0.13'));
        self::assertStringContainsString('INNER JOIN LATERAL', (new MySqlCompiler('8.0.14'))->compile($q)->sql);
    }

    #[TestDox('FULL JOIN is made of LEFT JOIN and the rows of the other side without a match')]
    public function testFullJoin(): void
    {
        $a = new Table('a');
        $b = new Table('b');
        $on = $b->getInteger('id')->equals($a->getInteger('id'));
        $q = (new SelectQuery())->from($a)->from($b, $on, JoinType::Full)->select(['x' => $a->getInteger('x'), 'y' => $b->getInteger('y')]);

        self::assertSame(
            'SELECT `t3`.`c1` AS `x`, `t3`.`c2` AS `y` FROM (SELECT `t1`.`x` AS `c1`, `t2`.`y` AS `c2` FROM `a` AS `t1` LEFT JOIN `b` AS `t2` ON `t2`.`id` = `t1`.`id`'
            . ' UNION ALL SELECT NULL AS `c1`, `t2`.`y` AS `c2` FROM `b` AS `t2` WHERE NOT EXISTS (SELECT 1 FROM `a` AS `t1` WHERE `t2`.`id` = `t1`.`id`)) AS `t3`',
            (new MySqlCompiler())->compile($q)->sql,
        );
    }

    #[TestDox('E15. FULL JOIN reads both sides twice: rows that could differ, and rows to lock, are refused')]
    public function testFullJoinRefused(): void
    {
        $a = new Table('a');
        $b = new Table('b');
        $some = (new SelectQuery(limit: 3))->from($b);
        $q = (new SelectQuery())->from($a)
            ->from($some, $b->getInteger('id')->equals($a->getInteger('id')), JoinType::Full)
            ->select(['id' => $a->getInteger('id')]);
        $this->assertRefuses(PlacementError::FeatureNotSupported, $q, new MySqlCompiler());

        $a = new Table('a');
        $b = new Table('b');
        $q = (new SelectQuery())->from($a)
            ->from($b, $b->getInteger('id')->equals($a->getInteger('id')), JoinType::Full)->lock()
            ->select(['id' => $a->getInteger('id')]);
        $this->assertRefuses(PlacementError::FeatureNotSupported, $q, new MySqlCompiler());
    }

    #[TestDox('OFFSET without LIMIT gets the documented "no limit" value')]
    public function testOffsetWithoutLimit(): void
    {
        $orders = new Table('orders');
        $q = (new SelectQuery(offset: 2))->from($orders)->select(['id' => $orders->getInteger('id')]);

        self::assertSame(
            'SELECT `t1`.`id` AS `id` FROM `orders` AS `t1` LIMIT 18446744073709551615 OFFSET 2',
            (new MySqlCompiler())->compile($q)->sql,
        );
    }

    private function valuesQuery(): Selection
    {
        $v = new Values(['id' => 1, 'is_new' => false], ['id' => 2, 'is_new' => true]);

        return (new SelectQuery())->from($v)->where($v->getBoolean('is_new'))->select(['id' => $v->getInteger('id')]);
    }

    private function assertRefuses(PlacementError $expected, Selection $query, MySqlCompiler $compiler): void
    {
        try {
            $compiler->compile($query);
        } catch (PlacementException $e) {
            self::assertSame($expected, $e->error, $e->getMessage());

            return;
        }

        self::fail('Expected ' . $expected->value . ', the query compiled.');
    }
}
