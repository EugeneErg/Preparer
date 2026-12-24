<?php

declare(strict_types=1);

namespace Tests\Syntax;

use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Enum\TimeUnit;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\Selection;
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
            static function (): Selection {
                $t = new Table('t');

                return (new SelectQuery())->from($t)->where($t->getString('s')->ilike('%a%'))->select([
                    'r' => $t->getNumeric('n')->round(1), 'm' => $t->getNumeric('id')->mod(2), 'i' => $t->n->toInteger(),
                    'p' => $t->getString('s')->position('c'), 'sub' => $t->getString('s')->substring(2, 3), 'l' => $t->getString('s')->padLeft(5, '0'),
                ]);
            },
            static fn (): Selection => Sql::select("SELECT round(n, 1) AS r, mod(id, 2) AS m, CAST(n AS integer) AS i, position('c' IN s) AS p,
                substring(s FROM 2 FOR 3) AS sub, lpad(s, 5, '0') AS l FROM t WHERE s ILIKE '%a%'"),
        );
    }

    #[TestDox('Dates: INTERVAL n UNIT and INTERVAL \'n units\', date_trunc, datediff, timestampdiff, extract(isodow)')]
    public function testDates(): void
    {
        $this->assertSame2(
            static function (): Selection {
                $t = new Table('t');
                $d = $t->getDateTime('d');

                return (new SelectQuery())->from($t)->select([
                    'a' => $d->plus(1, TimeUnit::Month), 'b' => $d->minus(2, TimeUnit::Day), 'w' => $d->truncate(TimeUnit::Week),
                    'dd' => $d->calendarDiff($t->getDateTime('e'), TimeUnit::Day), 'h' => $d->diff($t->getDateTime('e'), TimeUnit::Hour), 'dow' => $d->dayOfWeek(),
                ]);
            },
            static fn (): Selection => Sql::select("SELECT d + INTERVAL '1' MONTH AS a, d - INTERVAL '2' DAY AS b, date_trunc('week', d) AS w,
                date_diff('day', date_trunc('day', e), date_trunc('day', d)) AS dd, date_diff('hour', e, d) AS h, extract(isodow from d) AS dow FROM t"),
        );
    }

    #[TestDox('Aggregates: string_agg / group_concat with ORDER BY, FILTER (WHERE …), bool_and, stddev')]
    public function testAggregates(): void
    {
        $this->assertSame2(
            static function (): Selection {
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
            static fn (): Selection => Sql::select("SELECT g, LISTAGG(s, '|') WITHIN GROUP (ORDER BY id DESC) AS a, LISTAGG(s, ';') WITHIN GROUP (ORDER BY id) AS b,
                count(*) FILTER (WHERE n > 0) AS c, EVERY(b) AS ok, STDDEV_SAMP(n) AS sd FROM t GROUP BY g"),
        );
    }

    #[TestDox('GROUP BY ROLLUP (…) and … WITH ROLLUP are one thing; CUBE and GROUPING SETS are written by hand in MySQL')]
    public function testGrouping(): void
    {
        $rollup = static function (): Selection {
            $t = new Table('t');
            $q = (new SelectQuery())->from($t);

            return $q->groupByRollup($t->getString('g'))->select(['g' => $t->getString('g'), 't' => $q->grouping($t->getString('g')), 'n' => $q->count()]);
        };
        $this->assertSame2($rollup, static fn (): Selection => Sql::select('SELECT g, grouping(g) AS t, count(*) AS n FROM t GROUP BY ROLLUP (g)'));
        $this->assertSame2($rollup, static fn (): Selection => Sql::select('SELECT g, grouping(g) AS t, count(*) AS n FROM t GROUP BY g WITH ROLLUP'));

        $sets = Sql::select('SELECT g, id, count(*) AS n FROM t GROUP BY GROUPING SETS ((g, id), g, ())');
        self::assertStringContainsString('GROUPING SETS (("t1"."g", "t1"."id"), ("t1"."g"), ())', (new PostgresCompiler())->compile($sets)->sql);
        // MySQL: each row once per set, CROSS JOIN (1, 2, 3), the values outside a set NULL
        self::assertStringContainsString(
            'CROSS JOIN (SELECT 1 AS k UNION ALL SELECT 2 UNION ALL SELECT 3) AS `gs1` GROUP BY `gs1`.`k`',
            (new MySqlCompiler('8.0.46'))->compile($sets)->sql,
        );
    }

    #[TestDox('(FROM …).every(cond) / .some(cond): the same as $query->every() / some()')]
    public function testEverySome(): void
    {
        $this->assertSame2(
            static function (): Selection {
                $t = new Table('t');
                $u = new Table('u');
                $ids = (new SelectQuery())->from($u)->where($u->getString('g')->equals('b'));

                return (new SelectQuery())->from($t)
                    ->where($ids->every($t->getNumeric('id')->less($u->getNumeric('id'))))
                    ->select(['id' => $t->getNumeric('id')]);
            },
            static fn (): Selection => Sql::select("SELECT t.id FROM t WHERE (FROM u WHERE u.g = 'b').every(t.id < u.id)"),
        );
    }

    #[TestDox('Regular expressions: ~, ~*, !~, REGEXP and regexp_like / regexp_replace / regexp_substr')]
    public function testRegex(): void
    {
        $this->assertSame2(
            static function (): Selection {
                $t = new Table('t');
                $s = $t->getString('s');

                return (new SelectQuery())->from($t)
                    ->where($s->matches('^a', true)->and($s->matches('z')->not())->and($s->matches('b')))
                    ->select(['r' => $s->replaceMatches('a(\\d)', '<$1>', true), 'f' => $s->firstMatch('\\d+')]);
            },
            static fn (): Selection => Sql::select("SELECT TRANSLATE_REGEX('a(\\d)' FLAG 'i' IN s WITH '<$1>') AS r, SUBSTRING_REGEX('\\d+' IN s) AS f
                FROM t WHERE s LIKE_REGEX '^a' FLAG 'i' AND NOT s LIKE_REGEX 'z' AND s LIKE_REGEX 'b'"),
        );
    }

    #[TestDox('Bits: & | # ~ << >>, BIT_AND, BIT_OR, BIT_XOR — the same as the methods')]
    public function testBits(): void
    {
        $t = new Table('t', columns: ['a' => Column::integer(), 'b' => Column::integer()]);
        $this->assertSame2(
            static function () use ($t): Statement {
                $q = (new SelectQuery())->from($t);

                return $q->where($t->a->bitAnd(4)->notEquals(0))->groupBy($t->b)->select([
                    'x' => $t->b->bitOr(1)->bitXor(2), 'y' => $t->b->bitNot()->shiftLeft(3), 'z' => $q->bitXor($t->a->shiftRight($t->b), $t->a->greater(1)),
                ]);
            },
            static fn (): Statement => Sql::select("SELECT (b | 1) # 2 AS x, ~b << 3 AS y, BIT_XOR(a >> b) FILTER (WHERE a > 1) AS z FROM {$t} WHERE a & 4 <> 0 GROUP BY b"),
        );
    }

    #[TestDox('A database\'s own text (a view read back) keeps its spellings: LIMIT, ::, ~, REGEXP, = ANY (ARRAY[…]), backticks')]
    public function testNativeText(): void
    {
        $postgres = Sql::readBack("SELECT t.a::text AS a FROM t WHERE t.a ~ 'x' AND t.b = ANY (ARRAY['1', '2']) ORDER BY t.a LIMIT 5");
        $mysql = Sql::readBack("select `t`.`a` AS `a` from `t` where ((`t`.`a` regexp 'x') and (`t`.`b` != 1)) order by `t`.`a` limit 5");

        self::assertSame(5, $postgres->query->limit);
        self::assertSame(5, $mysql->query->limit);
    }

    #[TestDox('Mistakes are named: an INTERVAL alone, a unit that is not text, a separator for SUM')]
    public function testErrors(): void
    {
        foreach ([
            "SELECT INTERVAL '1' DAY * d AS x FROM t" => 'intervals are added to dates',
            "SELECT INTERVAL '1-2' DAY TO SECOND AS x FROM t" => 'Not an interval of the standard',
            'SELECT date_trunc(u, d) AS x FROM t' => 'unit is written as text',
            'SELECT sum(n ORDER BY id) AS x FROM t' => 'STRING_AGG',
            'SELECT round(n, 1, 2) AS x FROM t' => 'ROUND takes 1–2',
            'SELECT id FROM t WHERE id < ALL (SELECT id FROM u)' => 'o.every(x < o.total)',
            "SELECT id FROM t WHERE s LIKE_REGEX 'a' FLAG 'x'" => "are 'i' (ignore case) or 'c'",
            "SELECT id FROM t WHERE s ~ 'a'" => 'Write x LIKE_REGEX',
            'SELECT id FROM t ORDER BY id LIMIT 1 FETCH FIRST 1 ROWS ONLY' => 'write one of them',
            'SELECT id FROM t ORDER BY id OFFSET 1' => 'Write OFFSET n ROWS FETCH FIRST n ROWS ONLY',
            'SELECT length(s) AS x FROM t' => 'Write CHAR_LENGTH(x)',
            'SELECT a ^ 2 AS x FROM t' => '^ is XOR in MySQL and a power in PostgreSQL: write a # b or POWER(a, b).',
            'SELECT a | 1 & 2 AS x FROM t' => '| and & go in another order in MySQL than in PostgreSQL',
            'SELECT ~a + 1 AS x FROM t' => '(~a) + b or ~(a + b)',
            'SELECT 7 & 1.5 AS x FROM t' => 'Bits are of whole numbers',
            'SELECT 7 << 64 AS x FROM t' => 'A shift is from 0 to 63 bits, not 64.',
            'SELECT BIT_OR(DISTINCT a) AS x FROM t' => 'BIT_OR takes no DISTINCT.',
            'SELECT s::text AS x FROM t' => 'Write CAST(x AS type)',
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
