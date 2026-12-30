<?php

declare(strict_types=1);

namespace Tests\Syntax;

use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Source\Rows;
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
    #[TestDox('-- and /* */ are spaces, wherever a space may stand; what is quoted is no comment')]
    public function testComments(): void
    {
        $this->assertSame2(
            static fn (): Statement => Sql::statement("SELECT o.id AS x, 'a /* no */ -- b' AS s FROM orders o WHERE o.id = 1 GROUP BY o.id"),
            static fn (): Statement => Sql::statement(<<<'SQL'
                /* first */ SELECT o.id/* c */AS x, 'a /* no */ -- b' AS s -- it's
                FROM orders o /* it's /* one inside */ too
                */ WHERE o.id = 1 GROUP /**/ BY o.id /* last */
                SQL),
        );
        $this->assertSame2(
            static fn (): Statement => Sql::statement('TRUNCATE TABLE orders'),
            static fn (): Statement => Sql::statement("-- first\n/* a */ TRUNCATE /* b */ TABLE orders"),
        );

        foreach ([
            "SELECT o.id\nFROM orders o /* x" => 'The comment is not closed: */ is missing. At line 2, column 15: FROM orders o ▸/* x',
            'SELECT /*+ NO_ICP(o) */ o.id FROM orders o' => '/*! … */ and /*+ … */ are commands to a database, not comments, and are not supported. At line 1, column 8: SELECT ▸/*',
            'SELECT /*! STRAIGHT_JOIN */ o.id FROM orders o' => 'not supported. At line 1, column 8: SELECT ▸/*',
            "SELECT /* тут\nи тут */ o.id FRM orders o" => 'At line 2, column',
        ] as $sql => $message) {
            try {
                Sql::statement($sql);
                self::fail('Not refused: ' . $sql);
            } catch (SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    #[TestDox('A list is given for :name in IN, and by the object; elsewhere it is no value')]
    public function testListOfIn(): void
    {
        $orders = new Table('orders', columns: ['id' => Column::integer()]);
        $ids = [1, 2];
        $this->assertSame2(
            static fn (): Statement => Sql::statement("SELECT o.id FROM {$orders} o WHERE o.id IN (1, 2)"),
            static fn (): Statement => Sql::statement("SELECT o.id FROM {$orders} o WHERE {$orders->id->in(...$ids)}"),
        );
        $this->assertSame2(
            static fn (): Statement => Sql::statement("SELECT o.id FROM {$orders} o WHERE o.id IN (:ids)", ['ids' => $ids]),
            static fn (): Statement => Sql::statement("SELECT o.id FROM {$orders} o WHERE {$orders->id->in(...$ids)}"),
        );
        $this->assertSame2(
            static fn (): Statement => Sql::statement("SELECT o.id FROM {$orders} o WHERE o.id NOT IN (:ids)", ['ids' => []]),
            static fn (): Statement => Sql::statement("SELECT o.id FROM {$orders} o WHERE NOT FALSE"),
        );
        $this->expectException(SyntaxException::class);
        $this->expectExceptionMessage('A list is given for :ids, and a parameter is one value. A list is for IN (:ids). At line 1');
        Sql::select("SELECT o.id FROM {$orders} o WHERE o.id = :ids", ['ids' => $ids]);
    }

    #[TestDox('WITH read twice is reuse(): the same rows, one WITH entry; read once it is a subquery')]
    public function testWith(): void
    {
        $string = static fn (): Statement => Sql::statement("
            WITH paid AS (FROM orders o WHERE o.status = 'paid')
            SELECT a.total, b.total AS again FROM paid AS a LEFT JOIN paid AS b ON b.user_id = a.user_id
        ");
        $objects = static function (): Statement {
            $orders = new Table('orders');
            $paid = (new Rows())->from($orders)->where($orders->getString('status')->equals('paid'));
            $again = $paid->reuse();
            $o2 = $again->of($orders);

            return new SelectQuery(['total' => $orders->getNumeric('total'), 'again' => $o2->getNumeric('total')], (new Rows())->from($paid)
                ->from($again, $o2->getInteger('user_id')->equals($orders->getInteger('user_id')), JoinType::Left));
        };
        $this->assertSame2($objects, $string);

        $this->assertSame2(
            static function (): Statement {
                $orders = new Table('orders');

                return new SelectQuery(['total' => $orders->getNumeric('total')], (new Rows())->from((new Rows())->from($orders)));
            },
            static fn (): Statement => Sql::statement('WITH x AS (FROM orders o) SELECT x.total FROM x'),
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
                new SelectQuery(['id' => $staff->getInteger('id'), 'depth' => Sql::value(0)], (new Rows())->from($staff)->where($staff->getInteger('boss_id')->isNull())),
                static function (Recursive $tree): SelectQuery {
                    $staff = new Table('staff');

                    return new SelectQuery(['id' => $staff->getInteger('id'), 'depth' => $tree->getInteger('depth')->plus(1)], (new Rows())->from($staff)->from($tree, $staff->getInteger('boss_id')->equals($tree->getInteger('id'))));
                },
            );

            return new SelectQuery(['id' => $tree->getInteger('id'), 'depth' => $tree->getInteger('depth')], (new Rows())->from($tree)->where($tree->getInteger('depth')->greater(0)));
        };
        $this->assertSame2($objects, $string);
    }

    #[TestDox('SEARCH … SET, CYCLE … SET … USING: the names are columns of the tree')]
    public function testTree(): void
    {
        $table = static fn (): Table => new Table('staff', columns: ['id' => Column::integer(), 'name' => Column::text(), 'boss_id' => Column::integer()->nullable()]);
        $this->assertSame2(
            static function () use ($table): Statement {
                $staff = $table();
                $tree = Recursive::of(
                    (new Rows())->from($staff)->where($staff->getInteger('boss_id')->isNull())->select(['id' => $staff->getInteger('id'), 'name' => $staff->getString('name')]),
                    static function (Recursive $tree) use ($table): SelectQuery {
                        $staff = $table();

                        return (new Rows())->from($staff)->from($tree, $staff->getInteger('boss_id')->equals($tree->getInteger('id')))
                            ->select(['id' => $staff->getInteger('id'), 'name' => $staff->getString('name')]);
                    },
                    cycle: ['id'],
                );

                return (new Rows())->from($tree)->where($tree->looped()->not())->orderBy($tree->depthFirst('name', 'id'))->select(['id' => $tree->getInteger('id')]);
            },
            static fn (): Statement => Sql::statement("
                WITH RECURSIVE tree AS (
                    SELECT s.id, s.name FROM {$table()} s WHERE s.boss_id IS NULL
                    UNION ALL
                    SELECT c.id, c.name FROM {$table()} c JOIN tree t ON c.boss_id = t.id
                )
                SEARCH DEPTH FIRST BY name, id SET ord1
                CYCLE id SET looped USING path
                SELECT tree.id FROM tree WHERE NOT tree.looped ORDER BY ord1
            "),
        );

        $tree = 'WITH RECURSIVE t AS (SELECT a.id, a.n FROM a UNION ALL SELECT b.id, b.n FROM b JOIN t ON b.up = t.id) ';

        foreach ([
            'has no column "x"' => $tree . 'CYCLE x SET l USING p SELECT t.id FROM t',
            'has no column "p"' => $tree . 'CYCLE id SET l USING p SELECT t.p FROM t',
            'has a column "id" already' => $tree . 'SEARCH BREADTH FIRST BY n SET id SELECT t.id FROM t',
            'has a column "l" already' => $tree . 'SEARCH DEPTH FIRST BY n SET l CYCLE id SET l USING p SELECT t.id FROM t',
            'UNION drops no row found again' => str_replace('UNION ALL', 'UNION', $tree) . 'SEARCH DEPTH FIRST BY n SET o SELECT t.id FROM t ORDER BY o',
            'CYCLE is of a recursive query' => 'WITH t AS (FROM a) CYCLE id SET l USING p SELECT t.id FROM t',
        ] as $message => $sql) {
            try {
                Sql::statement($sql); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
                self::fail('Parsed: ' . $sql);
            } catch (SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    #[TestDox('Windows: OVER with PARTITION BY, ORDER BY, frames; a filter on a window outside its query')]
    public function testWindows(): void
    {
        $string = static fn (): Statement => Sql::statement('
            SELECT r.id, r.lag(r.total, 1, 0) OVER (PARTITION BY r.user_id ORDER BY r.total DESC) AS prev,
                   r.avg(r.total) OVER (ORDER BY r.id ROWS 2 PRECEDING) AS a, r.count(*) OVER () AS c
            FROM (FROM orders o) r
            WHERE r.row_number() OVER (PARTITION BY r.user_id ORDER BY r.total DESC) <= 3
        ');
        $objects = static function (): Statement {
            $orders = new Table('orders');
            $ranked = (new Rows())->from($orders);
            $w = $ranked->window()->partitionBy($orders->getInteger('user_id'))->orderBy($orders->getNumeric('total'), desc: true);

            return new SelectQuery(['id' => $orders->getInteger('id'), 'prev' => $w->lag($orders->getNumeric('total'), 1, 0),
                    'a' => $ranked->window()->orderBy($orders->getInteger('id'))->rows(-2, 0)->avg($orders->getNumeric('total')), 'c' => $ranked->window()->count()], (new Rows())->from($ranked)->where($w->rowNumber()->lessOrEquals(3)));
        };
        $this->assertSame2($objects, $string);
    }

    #[TestDox('FOR UPDATE OF … SKIP LOCKED; random()')]
    public function testLockAndRandom(): void
    {
        $this->assertSame2(
            static function (): Statement {
                $jobs = new Table('jobs');

                return new SelectQuery(['id' => $jobs->getInteger('id')], (new Rows(limit: 10))->from($jobs)->where($jobs->getString('state')->equals('new'))
                    ->orderBy(Sql::random())
                    ->lock(LockMode::Update, LockWait::SkipLocked, $jobs));
            },
            static fn (): Statement => Sql::statement("SELECT j.id FROM jobs j WHERE j.state = 'new' ORDER BY random() FETCH FIRST 10 ROWS ONLY FOR UPDATE OF j SKIP LOCKED"),
        );
        $this->assertSame2(
            static function (): Statement {
                $jobs = new Table('jobs');

                return new SelectQuery(['id' => $jobs->getInteger('id')], (new Rows())->from($jobs)->lock(LockMode::Share, LockWait::NoWait));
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
                $insert = (new Rows())->insert($users, ['email' => 'a@b', 'visits' => 1]);

                return $insert->onConflictUpdate(
                    ['email'],
                    ['visits' => $users->visits->plus($users->excluded()->visits)],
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
            static fn (): Statement => (new Rows())->insert($users(), ['email' => 'a@b'])->onConflictDoNothing(),
            static fn (): Statement => Sql::statement("INSERT INTO {$users()} (email) VALUES ('a@b') ON CONFLICT DO NOTHING"),
        );
        $this->assertSame2(
            static function (): Statement {
                $orders = new Table('orders');
                $x = (new Rows())->from($orders);
                $copy = new Rows();
                $copy = new SelectQuery(['id' => $orders->getInteger('id')], $copy->from($x));

                return new InsertQuery(new Table('archive'), $copy);
            },
            static fn (): Statement => Sql::statement('WITH x AS (FROM orders o) INSERT INTO archive (id) SELECT x.id FROM x'),
        );
    }

    #[TestDox('Refusals: a WITH entry reading itself, two sources of one name, DO UPDATE without a key, frames, LAG offsets')]
    public function testErrors(): void
    {
        foreach ([
            'reads itself' => 'WITH t AS (FROM t) SELECT t.id FROM t',
            'Two sources named "a"' => 'SELECT a.id FROM x a JOIN y a ON a.id = a.id',
            'DO UPDATE needs the key' => "INSERT INTO u (e) VALUES ('x') ON CONFLICT DO UPDATE SET e = excluded.e",
            'A frame starts before it ends' => 'SELECT SUM(o.t) OVER (ORDER BY o.id ROWS BETWEEN UNBOUNDED FOLLOWING AND CURRENT ROW) AS s FROM o',
            'takes a whole number' => 'SELECT LAG(o.t, o.n) OVER (ORDER BY o.id) AS p FROM o',
            'WITH names "x" twice' => 'WITH x AS (FROM a), x AS (FROM b) SELECT x.id FROM x',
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
                ->onConflictDoNothing(['name']),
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
