<?php

declare(strict_types=1);

namespace Tests\Syntax;

use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Recursive;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * WITH, windows, locks, upserts in the string syntax: each written as a string and with objects,
 * the same SQL in both dialects (docs/syntax.md, docs/queries.md).
 */
final class QueriesSyntaxTest extends TestCase
{
    #[TestDox('WITH read twice is reuse(): the same rows, one WITH entry; read once it is a subquery')]
    public function testWith(): void
    {
        $string = static fn (): Statement => Sql::statement("
            WITH paid AS (SELECT o.user_id, o.total FROM orders o WHERE o.status = 'paid')
            SELECT a.total, b.total AS again FROM paid AS a LEFT JOIN paid AS b ON b.user_id = a.user_id
        ");
        $objects = static function (): Statement {
            $orders = new Table('orders');
            $paid = (new SelectQuery())->from($orders)->where($orders->getString('status')->equals('paid'))
                ->select(['user_id' => $orders->getInteger('user_id'), 'total' => $orders->getNumeric('total')]);
            $again = $paid->reuse();
            $o2 = $again->of($orders);

            return (new SelectQuery())->from($paid)
                ->from($again, $o2->getInteger('user_id')->equals($orders->getInteger('user_id')), JoinType::Left)
                ->select(['total' => $orders->getNumeric('total'), 'again' => $o2->getNumeric('total')]);
        };
        $this->assertSame2($objects, $string);

        $this->assertSame2(
            static function (): Statement {
                $orders = new Table('orders');

                return (new SelectQuery())->from((new SelectQuery())->from($orders)->select(['total' => $orders->getNumeric('total')]))
                    ->select(['total' => $orders->getNumeric('total')]);
            },
            static fn (): Statement => Sql::statement('WITH x AS (SELECT o.total FROM orders o) SELECT x.total FROM x'),
        );
    }

    #[TestDox('WITH RECURSIVE: anchor UNION ALL step, the columns named in the list and taken by position')]
    public function testRecursive(): void
    {
        $string = static fn (): Statement => Sql::statement('
            WITH RECURSIVE tree (id, depth) AS (
                SELECT s.id, 0 FROM staff s WHERE s.boss_id IS NULL
                UNION ALL
                SELECT c.id, t.depth + 1 FROM staff c JOIN tree t ON c.boss_id = t.id
            )
            SELECT tree.id, tree.depth FROM tree WHERE tree.depth > 0
        ');
        $objects = static function (): Statement {
            $staff = new Table('staff');
            $tree = Recursive::of(
                (new SelectQuery())->from($staff)->where($staff->getInteger('boss_id')->isNull())
                    ->select(['id' => $staff->getInteger('id'), 'depth' => Sql::value(0)]),
                static function (Recursive $tree): SelectQuery {
                    $staff = new Table('staff');

                    return (new SelectQuery())->from($staff)->from($tree, $staff->getInteger('boss_id')->equals($tree->getInteger('id')))
                        ->select(['id' => $staff->getInteger('id'), 'depth' => $tree->getInteger('depth')->plus(1)]);
                },
            );

            return (new SelectQuery())->from($tree)->where($tree->getInteger('depth')->greater(0))
                ->select(['id' => $tree->getInteger('id'), 'depth' => $tree->getInteger('depth')]);
        };
        $this->assertSame2($objects, $string);
    }

    #[TestDox('Windows: OVER with PARTITION BY, ORDER BY, frames; a filter on a window outside its query')]
    public function testWindows(): void
    {
        $string = static fn (): Statement => Sql::statement('
            SELECT r.id, r.prev FROM (
                SELECT o.id,
                       ROW_NUMBER() OVER (PARTITION BY o.user_id ORDER BY o.total DESC) AS n,
                       LAG(o.total, 1, 0) OVER (PARTITION BY o.user_id ORDER BY o.total DESC) AS prev,
                       AVG(o.total) OVER (ORDER BY o.id ROWS 2 PRECEDING) AS a,
                       COUNT(*) OVER () AS c
                FROM orders o
            ) r
            WHERE r.n <= 3
        ');
        $objects = static function (): Statement {
            $orders = new Table('orders');
            $ranked = (new SelectQuery())->from($orders);
            $w = $ranked->window()->partitionBy($orders->getInteger('user_id'))->orderBy($orders->getNumeric('total'), desc: true);
            $ranked->select([
                'id' => $orders->getInteger('id'),
                'n' => $w->rowNumber(),
                'prev' => $w->lag($orders->getNumeric('total'), 1, 0),
                'a' => $ranked->window()->orderBy($orders->getInteger('id'))->rows(-2, 0)->avg($orders->getNumeric('total')),
                'c' => $ranked->window()->count(),
            ]);

            return (new SelectQuery())->from($ranked)->where($w->rowNumber()->lessOrEquals(3))
                ->select(['id' => $orders->getInteger('id'), 'prev' => $w->lag($orders->getNumeric('total'), 1, 0)]);
        };
        $this->assertSame2($objects, $string);
    }

    #[TestDox('FOR UPDATE OF … SKIP LOCKED; random()')]
    public function testLockAndRandom(): void
    {
        $this->assertSame2(
            static function (): Statement {
                $jobs = new Table('jobs');

                return (new SelectQuery(limit: 10))->from($jobs)->where($jobs->getString('state')->equals('new'))
                    ->orderBy(Sql::random())->select(['id' => $jobs->getInteger('id')])
                    ->lock(LockMode::Update, LockWait::SkipLocked, $jobs);
            },
            static fn (): Statement => Sql::statement("SELECT j.id FROM jobs j WHERE j.state = 'new' ORDER BY random() FETCH FIRST 10 ROWS ONLY FOR UPDATE OF j SKIP LOCKED"),
        );
        $this->assertSame2(
            static function (): Statement {
                $jobs = new Table('jobs');

                return (new SelectQuery())->from($jobs)->select(['id' => $jobs->getInteger('id')])->lock(LockMode::Share, LockWait::NoWait);
            },
            static fn (): Statement => Sql::statement('SELECT j.id FROM jobs j FOR SHARE NOWAIT'),
        );
    }

    #[TestDox('ON CONFLICT … DO UPDATE with excluded.col and a condition; DO NOTHING; WITH before INSERT')]
    public function testUpsert(): void
    {
        // MySQL takes the key only when the schema shows it is the only one: the table has its columns
        $users = static fn (): Table => new Table('users', columns: [
            'id' => Column::bigInt()->identity()->primaryKey(),
            'email' => Column::varchar(50)->notNull()->unique(),
            'visits' => Column::integer()->notNull(),
        ]);
        $this->assertSame2(
            static function () use ($users): Statement {
                $users = $users();
                $insert = (new InsertQuery($users))->set(['email' => 'a@b', 'visits' => 1]);

                return $insert->onConflictUpdate(
                    ['email'],
                    ['visits' => $users->visits->plus($insert->excluded($users->visits))],
                    $users->visits->less(100),
                );
            },
            static function () use ($users): Statement {
                $u = $users();

                return Sql::statement("
                    INSERT INTO {$u} (email, visits) VALUES ('a@b', 1)
                    ON CONFLICT (email) DO UPDATE SET visits = {$u}.visits + excluded.visits WHERE {$u}.visits < 100
                ");
            },
        );
        $this->assertSame2(
            static fn (): Statement => (new InsertQuery($users()))->set(['email' => 'a@b'])->onConflictDoNothing(),
            static fn (): Statement => Sql::statement("INSERT INTO {$users()} (email) VALUES ('a@b') ON CONFLICT DO NOTHING"),
        );
        $this->assertSame2(
            static function (): Statement {
                $orders = new Table('orders');
                $x = (new SelectQuery())->from($orders)->select(['id' => $orders->getInteger('id')]);
                $copy = new SelectQuery();
                $copy->from($x)->select(['id' => $orders->getInteger('id')]);

                return new InsertQuery(new Table('archive'), $copy);
            },
            static fn (): Statement => Sql::statement('WITH x AS (SELECT o.id FROM orders o) INSERT INTO archive (id) SELECT x.id FROM x'),
        );
    }

    #[TestDox('Refusals: a WITH entry reading itself, two sources of one name, DO UPDATE without a key, frames, LAG offsets')]
    public function testErrors(): void
    {
        foreach ([
            'reads itself' => 'WITH t AS (SELECT t.id FROM t) SELECT t.id FROM t',
            'Two sources named "a"' => 'SELECT a.id FROM x a JOIN y a ON a.id = a.id',
            'DO UPDATE needs the key' => "INSERT INTO u (e) VALUES ('x') ON CONFLICT DO UPDATE SET e = excluded.e",
            'A frame starts before it ends' => 'SELECT SUM(o.t) OVER (ORDER BY o.id ROWS BETWEEN UNBOUNDED FOLLOWING AND CURRENT ROW) AS s FROM o',
            'takes a whole number' => 'SELECT LAG(o.t, o.n) OVER (ORDER BY o.id) AS p FROM o',
            'WITH names "x" twice' => 'WITH x AS (SELECT a.id FROM a), x AS (SELECT b.id FROM b) SELECT x.id FROM x',
        ] as $message => $sql) {
            try {
                Sql::statement($sql);
                self::fail('Parsed: ' . $sql);
            } catch (SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    #[TestDox('INSERT … VALUES (…), (…) is an insert from Values, with constants and functions in the cells')]
    public function testInsertSeveralRows(): void
    {
        $table = static fn (): Table => new Table('t', columns: [
            'id' => Column::integer()->identity()->primaryKey(),
            'name' => Column::string(10)->unique(),
            'at' => Column::dateTime()->nullable(),
        ]);
        $this->assertSame2(
            static fn (): Statement => (new InsertQuery($table(), new \EugeneErg\Preparer\Source\Values(['name' => 'a', 'at' => Sql::now()], ['name' => 'b', 'at' => null])))
                ->onConflictDoNothing('name'),
            static function () use ($table): Statement {
                $t = $table();

                return Sql::insert("INSERT INTO {$t} (name, at) VALUES ('a', CURRENT_TIMESTAMP), ('b', NULL) ON CONFLICT (name) DO NOTHING");
            },
        );
    }

    /**
     * @param \Closure(): Statement $objects
     * @param \Closure(): Statement $string
     */
    private function assertSame2(\Closure $objects, \Closure $string): void
    {
        foreach ([new PostgresCompiler(), new MySqlCompiler('8.0.46')] as $compiler) {
            $a = $compiler->compile($objects());
            $b = $compiler->compile($string());
            self::assertEquals([$a->sql, $a->params], [$b->sql, $b->params]);
        }
    }
}
