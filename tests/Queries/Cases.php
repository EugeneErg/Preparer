<?php

declare(strict_types=1);

namespace Tests\Queries;

use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Query\UpdateQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Recursive;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Union;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Type\NumericType;
use EugeneErg\Preparer\Type\StringType;

/** The statements of QueriesTest, built fresh for each compilation. */
final class Cases
{
    /**
     * @return Table<array{id: Column<NumericType>, email: Column<StringType>, visits: Column<NumericType>, seen: Column<NumericType>}>
     */
    public static function users(): Table
    {
        return new Table('users', columns: [
            'id' => Column::bigInt()->identity()->primaryKey(),
            'email' => Column::varchar(255)->notNull()->unique(),
            'visits' => Column::integer()->notNull()->default(0),
            'seen' => Column::integer()->nullable(),
        ]);
    }

    public static function cte(): Statement
    {
        $orders = new Table('orders');
        $paid = (new Rows())->from($orders)->where($orders->getString('status')->equals('paid'));
        $again = $paid->copy();
        $ordersAgain = $again->of($orders);
        $users = new Table('users');

        return new SelectQuery([
                'name' => $users->getString('name'),
                'paid' => $orders->getNumeric('total'),
                'again' => $ordersAgain->getNumeric('total'),
                'status' => $ordersAgain->getString('status'), // lifted through WITH
                'n' => $again->count(),
            ], (new Rows())->from($users)
            ->from($paid, $orders->getInteger('user_id')->equals($users->getInteger('id')))
            ->from($again, $ordersAgain->getInteger('user_id')->equals($users->getInteger('id')), JoinType::Left));
    }

    /** Used once: a subquery as always. */
    public static function once(): Statement
    {
        $orders = new Table('orders');
        $paid = (new Rows())->from($orders)->where($orders->getString('status')->equals('paid'));

        return new SelectQuery(['total' => $orders->getNumeric('total')], (new Rows())->from($paid));
    }

    /** The query reads its outside (this user), so WITH cannot hold it: each occurrence is written in place. */
    public static function correlated(): Statement
    {
        $users = new Table('users');
        $orders = new Table('orders');
        $mine = (new Rows())->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')));
        $again = $mine->copy();

        return new SelectQuery(['a' => $orders->getInteger('id'), 'b' => $again->of($orders)->getInteger('id')], (new Rows())->from($users)->from($mine)->from($again));
    }

    /** Two draws of a random prize: copy() — two draws, reuse() — the same prize twice. */
    public static function draw(bool $same): Statement
    {
        $prizes = new Table('prizes');
        $draw = (new Rows(limit: 1))->from($prizes)->orderBy(Sql::random());
        $again = $same ? $draw->reuse() : $draw->copy();

        return new SelectQuery(['a' => $prizes->getInteger('id'), 'b' => $again->of($prizes)->getInteger('id')], (new Rows())->from($draw)->from($again));
    }

    public static function recursive(): Statement
    {
        $staff = new Table('staff');
        $tree = Recursive::of(
            new SelectQuery(['id' => $staff->getInteger('id'), 'depth' => Sql::value(0)], (new Rows())->from($staff)->where($staff->getInteger('boss_id')->isNull())),
            static function (Recursive $tree): SelectQuery {
                $staff = new Table('staff');

                return new SelectQuery(['depth' => $tree->getInteger('depth')->plus(1), 'id' => $staff->getInteger('id')], (new Rows())->from($staff)->from($tree, $staff->getInteger('boss_id')->equals($tree->id)));
            },
        );

        return (new InsertQuery(new Table('levels'), new SelectQuery(['id' => $tree->id, 'depth' => $tree->depth], (new Rows())->from($tree))));
    }

    public static function except(): Statement
    {
        $a = new Table('a');
        $b = new Table('b');
        $except = Union::except(
            true,
            new SelectQuery(['x' => $a->getInteger('x'), 'y' => $a->getString('y')], (new Rows())->from($a)),
            new SelectQuery(['y' => $b->getString('y'), 'x' => $b->getInteger('x')], (new Rows())->from($b)),
        );

        return new SelectQuery(['x' => $except->getInteger('x')], (new Rows())->from($except));
    }

    public static function window(): Statement
    {
        $orders = new Table('orders');
        $ranked = (new Rows())->from($orders);
        $w = $ranked->window()->partitionBy($orders->getInteger('user_id'))->orderBy($orders->getNumeric('total'), desc: true);

        return new SelectQuery([
                'id' => $orders->getInteger('id'),
                'previous' => $w->lag($orders->getNumeric('total'), 1, 0),
                'average' => $w->rows(-2, 0)->avg($orders->getNumeric('total')),
            ], (new Rows())->from($ranked)
            ->where($w->rowNumber()->lessOrEquals(3)));
    }

    public static function upsert(): Statement
    {
        $users = self::users();
        $insert = (new InsertQuery($users))->set(['email' => 'a@b.c', 'visits' => 1]);

        return $insert->onConflictUpdate(
            ['email'],
            ['visits' => $users->visits->plus($insert->excluded($users->visits)), 'seen' => $users->visits],
            $users->visits->less(100),
        );
    }

    public static function doNothing(): Statement
    {
        return (new InsertQuery(self::users()))->set(['email' => 'a@b.c'])->onConflictDoNothing('email');
    }

    public static function update(): Statement
    {
        $users = self::users();

        return (new UpdateQuery($users))->set(['visits' => 0, 'seen' => $users->visits]);
    }

    public static function lock(): Statement
    {
        $jobs = new Table('jobs');
        $users = new Table('users');

        return new SelectQuery(['id' => $jobs->getInteger('id')], (new Rows())->from($jobs)->from($users, $users->getInteger('id')->equals($jobs->getInteger('user_id')))
            ->where($jobs->getString('state')->equals('new'))
            ->lock(LockMode::Update, LockWait::SkipLocked, $jobs));
    }
}
