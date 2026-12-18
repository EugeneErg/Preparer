<?php

declare(strict_types=1);

namespace Tests\Syntax;

use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Enum\TimeUnit;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** Functions, aggregates and grouping written as a string and with objects: the same SQL (docs/functions.md). */
final class FunctionsSyntaxTest extends TestCase
{
    #[TestDox('Number and string functions, CAST, ILIKE, POSITION … IN, SUBSTRING … FROM … FOR')]
    public function testScalars(): void
    {
        $this->assertSame2(
            static function (): SelectQuery {
                $t = new Table('t');

                return (new SelectQuery())->from($t)->where($t->getString('s')->ilike('%a%'))->select([
                    'r' => $t->getNumeric('n')->round(1), 'm' => $t->getNumeric('id')->mod(2), 'i' => $t->getNumeric('n')->toInteger(),
                    'p' => $t->getString('s')->position('c'), 'sub' => $t->getString('s')->substring(2, 3), 'l' => $t->getString('s')->padLeft(5, '0'),
                ]);
            },
            static fn (): SelectQuery => Sql::select("SELECT round(n, 1) AS r, mod(id, 2) AS m, CAST(n AS integer) AS i, position('c' IN s) AS p,
                substring(s FROM 2 FOR 3) AS sub, lpad(s, 5, '0') AS l FROM t WHERE s ILIKE '%a%'"),
        );
    }

    #[TestDox('Dates: INTERVAL n UNIT and INTERVAL \'n units\', date_trunc, datediff, timestampdiff, extract(isodow)')]
    public function testDates(): void
    {
        $this->assertSame2(
            static function (): SelectQuery {
                $t = new Table('t');
                $d = $t->getDateTime('d');

                return (new SelectQuery())->from($t)->select([
                    'a' => $d->plus(1, TimeUnit::Month), 'b' => $d->minus(2, TimeUnit::Day), 'w' => $d->truncate(TimeUnit::Week),
                    'dd' => $d->diff($t->getDateTime('e'), TimeUnit::Day), 'h' => $d->diff($t->getDateTime('e'), TimeUnit::Hour), 'dow' => $d->dayOfWeek(),
                ]);
            },
            static fn (): SelectQuery => Sql::select("SELECT d + INTERVAL 1 MONTH AS a, d - INTERVAL '2 days' AS b, date_trunc('week', d) AS w,
                datediff(d, e) AS dd, timestampdiff(hour, e, d) AS h, extract(isodow from d) AS dow FROM t"),
        );
    }

    #[TestDox('Aggregates: string_agg / group_concat with ORDER BY, FILTER (WHERE …), bool_and, stddev')]
    public function testAggregates(): void
    {
        $this->assertSame2(
            static function (): SelectQuery {
                $t = new Table('t');
                $q = (new SelectQuery())->from($t);

                return $q->groupBy($t->getString('g'))->select([
                    'g' => $t->getString('g'),
                    'a' => $q->stringAgg($t->getString('s'), '|', [[$t->getNumeric('id'), true]]),
                    'b' => $q->stringAgg($t->getString('s'), ';', [$t->getNumeric('id')]),
                    'c' => $q->count(filter: $t->getNumeric('n')->greater(0)),
                    'ok' => $q->boolAnd($t->getBoolean('b')),
                    'sd' => $q->stdDev($t->getNumeric('n')),
                ]);
            },
            static fn (): SelectQuery => Sql::select("SELECT g, string_agg(s, '|' ORDER BY id DESC) AS a, group_concat(s ORDER BY id SEPARATOR ';') AS b,
                count(*) FILTER (WHERE n > 0) AS c, bool_and(b) AS ok, stddev(n) AS sd FROM t GROUP BY g"),
        );
    }

    #[TestDox('GROUP BY ROLLUP (…) and … WITH ROLLUP are one thing; CUBE and GROUPING SETS are PostgreSQL only')]
    public function testGrouping(): void
    {
        $rollup = static function (): SelectQuery {
            $t = new Table('t');
            $q = (new SelectQuery())->from($t);

            return $q->groupByRollup($t->getString('g'))->select(['g' => $t->getString('g'), 't' => $q->grouping($t->getString('g')), 'n' => $q->count()]);
        };
        $this->assertSame2($rollup, static fn (): SelectQuery => Sql::select('SELECT g, grouping(g) AS t, count(*) AS n FROM t GROUP BY ROLLUP (g)'));
        $this->assertSame2($rollup, static fn (): SelectQuery => Sql::select('SELECT g, grouping(g) AS t, count(*) AS n FROM t GROUP BY g WITH ROLLUP'));

        $sets = Sql::select('SELECT g, id, count(*) AS n FROM t GROUP BY GROUPING SETS ((g, id), g, ())');
        self::assertStringContainsString('GROUPING SETS (("t1"."g", "t1"."id"), ("t1"."g"), ())', (new PostgresCompiler())->compile($sets)->sql);
        $this->expectException(PlacementException::class);
        $this->expectExceptionMessage('[E15]');
        (new MySqlCompiler('8.0.46'))->compile($sets);
    }

    #[TestDox('x < ALL (query), x = ANY (query)')]
    public function testQuantified(): void
    {
        $this->assertSame2(
            static function (): SelectQuery {
                $t = new Table('t');
                $u = new Table('u');
                $ids = (new SelectQuery())->from($u)->select(['id' => $u->getNumeric('id')]);

                return (new SelectQuery())->from($t)->where($t->getNumeric('id')->less(Sql::all($ids)))->select(['id' => $t->getNumeric('id')]);
            },
            static fn (): SelectQuery => Sql::select('SELECT t.id FROM t WHERE t.id < ALL (SELECT u.id FROM u)'),
        );
    }

    #[TestDox('Mistakes are named: an INTERVAL alone, a unit that is not text, a separator for SUM')]
    public function testErrors(): void
    {
        foreach ([
            'SELECT INTERVAL 1 DAY AS x FROM t' => 'INTERVAL is added',
            'SELECT date_trunc(u, d) AS x FROM t' => 'unit is written as text',
            'SELECT sum(n ORDER BY id) AS x FROM t' => 'STRING_AGG',
            'SELECT round(n, 1, 2) AS x FROM t' => 'ROUND takes 1–2',
        ] as $sql => $message) {
            try {
                Sql::select($sql);
                self::fail('No error for ' . $sql);
            } catch (SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage(), $sql);
            }
        }
    }

    private function assertSame2(\Closure $objects, \Closure $string): void
    {
        foreach ([new PostgresCompiler(), new MySqlCompiler('8.0.46')] as $compiler) {
            $a = $compiler->compile($objects());
            $b = $compiler->compile($string());
            self::assertEquals([$a->sql, $a->params], [$b->sql, $b->params]);
        }
    }
}
