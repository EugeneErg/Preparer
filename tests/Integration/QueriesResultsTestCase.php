<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Query\UpdateQuery;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\Language;
use EugeneErg\Preparer\Compiler\Compiler;
use Tests\Connection;
use EugeneErg\Preparer\Ddl\CreateCollation;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropCollation;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Query\DeleteQuery;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\Index;
use EugeneErg\Preparer\Source\Recursive;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Union;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** WITH, INTERSECT/EXCEPT, windows, upserts, locks and transactions on a real database: docs/queries.md. */
abstract class QueriesResultsTestCase extends TestCase
{
    private ?Connection $db = null;

    private ?PDO $pdo = null;

    abstract protected static function connect(): ?PDO;

    /** A clean place for the tables of this test. */
    abstract protected static function prepare(PDO $pdo): void;

    /** Another compiler for the same database, to run what it emulates (MySQL before 8.0.31, PostgreSQL before 13). */
    protected function older(): ?Compiler
    {
        return null;
    }

    protected function setUp(): void
    {
        $pdo = static::connect();

        if ($pdo === null) {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        static::prepare($pdo);
        $this->pdo = $pdo;
        $this->db = new Connection($pdo);
        $staff = self::staff();
        $this->db()->execute(new DropTable([$staff], ifExists: true));
        $this->db()->execute(new CreateTable($staff));

        foreach ([['Boss', null, 'a', 50], ['Dev', 1, 'a', 30], ['Jr', 2, 'a', 10], ['Ops', 1, 'b', 30], ['QA', 4, 'b', 20]] as [$name, $boss, $team, $salary]) {
            $this->db()->execute((new Rows())->insert($staff, ['name' => $name, 'boss_id' => $boss, 'team' => $team, 'salary' => $salary]));
        }
    }

    /**
     * @return Table<array{id: Column<\EugeneErg\Preparer\Type\NumericType>, name: Column<\EugeneErg\Preparer\Type\StringType>,
     *     boss_id: Column<\EugeneErg\Preparer\Type\NumericType>, team: Column<\EugeneErg\Preparer\Type\StringType>,
     *     salary: Column<\EugeneErg\Preparer\Type\NumericType>}>
     */
    private static function staff(): Table
    {
        return new Table('q_staff', columns: [
            'id' => Column::integer()->identity()->primaryKey(), // ids 1…5 in the order of setUp()
            'name' => Column::varchar(20)->notNull()->unique(),
            'boss_id' => Column::integer()->nullable(),
            'team' => Column::varchar(5)->notNull(),
            'salary' => Column::integer()->notNull(),
        ]);
    }

    #[TestDox('SELECT of a table, of a union, of an array, of rows, of nothing')]
    public function testSelectOf(): void
    {
        $s = self::staff();
        $db = $this->db();
        self::assertCount(5, $db->fetchAll(new SelectQuery(['name' => $s->name], $s)));
        $v = new Values(['n' => 1], ['n' => 2]);
        self::assertSame([['n' => 1], ['n' => 2]], $db->fetchAll(new SelectQuery(['n' => $v->getInteger('n')], $v)));
        self::assertSame([['one' => 1]], $db->fetchAll(new SelectQuery(['one' => Sql::value(1)])));
        $union = new Union(false, new SelectQuery(['id' => $s->id], $s), new SelectQuery(['id' => $s->salary], $s));
        self::assertCount(10, $db->fetchAll(new SelectQuery($union->all(), $union)));

        $first = (new Rows(limit: 1))->from($s)->orderBy($s->id);
        self::assertSame([[['name' => 'Boss']], [['id' => 1]]], [$db->fetchAll(new SelectQuery(['name' => $s->name], $first)), $db->fetchAll(new SelectQuery(['id' => $s->id], $first))]);
    }

    #[TestDox('select(), insert(), update() and delete() of rows are the short of the classes; what they return goes into no other query')]
    public function testShort(): void
    {
        $s = self::staff();
        $rows = (new Rows())->from($s)->where($s->salary->greater(40));
        $query = $rows->select(['id' => $s->id]);

        foreach ([
            [$query, new SelectQuery(['id' => $s->id], $rows)],
            [$rows->insert($s, ['name' => $s->name]), new InsertQuery($s, new SelectQuery(['name' => $s->name], $rows))],
            [(new Rows())->insert($s, ['name' => 'x']), new InsertQuery($s, new SelectQuery(['name' => Sql::value('x')]))],
            [$rows->update($s, ['name' => 'x']), new UpdateQuery($s, new SelectQuery(['name' => Sql::value('x')], $rows))],
            [(new Rows())->from($s)->update($s, ['name' => 'x']), new UpdateQuery($s, new SelectQuery(['name' => Sql::value('x')], $s))],
            [$rows->delete($s), new DeleteQuery($s, $rows)],
        ] as [$short, $full]) {
            self::assertEquals([$this->db()->compile($full)->sql, $this->db()->compile($full)->params], [$this->db()->compile($short)->sql, $this->db()->compile($short)->params]);
        }

        // called by PHP itself, as from a file without strict_types: an object is made a string where one is taken
        foreach ([
            'from' => [[new Rows(), 'from'], 'must be of type'],
            'correlate' => [[new Rows(), 'correlate'], 'must be of type'],
            'in' => [[$s->id, 'in'], 'SelectQuery is no value'],
            'equals' => [[$s->id, 'equals'], 'SelectQuery is no value'],
            'coalesce' => [[$s->name, 'coalesce'], 'SelectQuery is no value'],
            // @phpstan-ignore argument.type (what is refused)
            'list' => [static fn (SelectQuery $q) => (new Rows())->from(self::staff())->select(['x' => $q]), '"x" of the list is'],
            'string' => [static fn (SelectQuery $q) => Sql::select("SELECT x.id FROM {$q} x"), 'is not a source'],
        ] as $where => [$call, $message]) {
            try {
                call_user_func($call, $query);
                self::fail('A query stood in ' . $where);
            } catch (\TypeError|\LogicException $e) {
                self::assertStringContainsString($message, $e->getMessage(), $where);
            }
        }
    }

    #[TestDox('a || b and CONCAT(a, b) are one: NULL if a part is, what is no text by its text')]
    public function testJoinedTexts(): void
    {
        $t = new Table('q_join', columns: [
            'id' => Column::integer()->notNull(), 'a' => Column::varchar(9)->nullable(), 'n' => Column::integer()->nullable(), 'd' => Column::decimal(9, 2)->nullable(),
            'b' => Column::boolean()->nullable(), 'at' => Column::dateTime()->nullable(),
        ]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $this->db()->execute(Sql::insert("INSERT INTO {$t} (id, a, n, d, b, at) VALUES (1, 'q', 5, 1.5, TRUE, TIMESTAMP '2026-01-02 03:04:05'), (2, NULL, NULL, NULL, NULL, NULL)"));
        $rows = $this->db()->fetchAll(Sql::select(<<<SQL
            SELECT CONCAT(a, 'x') AS a, a || 'x' AS b, CONCAT(a, n, d) AS c, n || d AS d, b || '' AS e, at || '' AS f, a || 1.5 || TRUE AS g, COALESCE(a, '') || 'x' AS h
            FROM {$t} ORDER BY id
            SQL));
        self::assertSame(['a' => 'qx', 'b' => 'qx', 'c' => 'q51.50', 'd' => '51.50', 'e' => 'true', 'f' => '2026-01-02 03:04:05', 'g' => 'q1.5true', 'h' => 'qx'], $rows[0]);
        self::assertSame(['a' => null, 'b' => null, 'c' => null, 'd' => null, 'e' => null, 'f' => null, 'g' => null, 'h' => 'x'], $rows[1]);
        $this->db()->execute(new DropTable([$t]));

        $this->expectExceptionMessage('is not converted to string');
        Sql::expr("CONCAT(INTERVAL '2' MONTH, 'x')");
    }

    #[TestDox('A constant in place of a decimal has as many digits after the point')]
    public function testScale(): void
    {
        $t = new Table('q_scale', columns: ['id' => Column::integer()->notNull(), 'total' => Column::decimal(9, 2)->nullable()]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $none = (new Rows())->from($t);
        self::assertSame(['s' => '0.00', 'm' => '0.00', 'n' => 0], $this->db()->fetchOne($none->select(['s' => $none->sum($t->total)->coalesce(0), 'm' => $none->max($t->total)->coalesce(0), 'n' => $none->max($t->id)->coalesce(0)])));

        $this->db()->execute(Sql::insert("INSERT INTO {$t} (id, total) VALUES (1, 3.5), (2, NULL)"));
        self::assertSame(
            [['a' => '3.50', 'b' => '3.50', 'c' => '5.00', 'd' => '4.00'], ['a' => '-1.50', 'b' => '7.00', 'c' => '5.00', 'd' => null]],
            $this->db()->fetchAll(Sql::select("SELECT COALESCE(total, -1.5) AS a, CASE WHEN id = 1 THEN total ELSE 7 END AS b, GREATEST(total, 5) AS c, COALESCE(total + 0.5, NULL) AS d FROM {$t} ORDER BY id")),
        );

        // rows attached: none of them for the second
        $o = $t->copy();
        $rows = (new Rows())->from($t)->orderBy($t->id);
        $own = $rows->correlate($o, $o->id->equals($t->id->plus(1)));
        self::assertSame([['s' => '0.00'], ['s' => '0.00']], $this->db()->fetchAll($rows->select(['s' => $own->sum($o->total)->coalesce(0)])));
        $this->db()->execute(new DropTable([$t]));
    }

    #[TestDox('Strings are compared by the rules of a language, the same in both databases')]
    public function testCollate(): void
    {
        $sorted = function (Language $language, string $letters): string {
            $words = explode(' ', $letters);
            shuffle($words);
            $v = new Values(...array_map(static fn (string $w): array => ['w' => $w], $words));
            $rows = (new Rows())->from($v)->orderBy($v->getString('w')->collate($language));

            return implode(' ', array_column($this->db()->fetchAll($rows->select(['w' => $v->getString('w')])), 'w'));
        };

        foreach ([
            'de' => 'a A ä Ä az b o ö oz s ß st z', 'sv' => 'a A az b o oz z å ä ö', 'da' => 'a b o z æ ø å', 'nb' => 'a b o z æ ø å', 'es' => 'n ña o', 'cs' => 'c č d h ch i',
            'hu' => 'c cs d g gy h', 'pl' => 'a ą b l ł m z ź ż', 'tr' => 'ı i j', 'lt' => 'i į y j', 'et' => 's š z ž t õ ä ö ü', 'ru' => 'е ё ж я a', 'uk' => 'г ґ д і ї й я a',
            'sr' => 'д ђ е a', 'ro' => 'a ă â b s ș t ț', 'ja' => 'あ ア い か カ', 'en' => 'a A é f', 'zh' => '国 文 中',
        ] as $code => $letters) {
            self::assertSame($letters, $sorted(Language::from($code), $letters), $code);
        }

        foreach (Language::cases() as $language) {
            self::assertSame('a b', $sorted($language, 'a b'), $language->name);
        }

        // whatever compares, and in a string of SQL
        $one = fn (string $sql): mixed => array_values($this->db()->fetchOne(Sql::select($sql)) ?? [])[0]; // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
        self::assertSame([true, false], [$one("SELECT 'ä' COLLATE de < 'z' AS x"), $one("SELECT 'ä' COLLATE sv < 'z' AS x")]);
        self::assertSame('ä', $one("SELECT MAX(v.w COLLATE sv) AS x FROM (VALUES ('ä'), ('z')) v (w)"));
        self::assertTrue($one("SELECT ('a' || 'b') COLLATE is = 'ab' AS x"));
        self::assertSame('Ärger', $one("SELECT v.w AS x FROM (VALUES ('Zorn'), ('Ärger')) v (w) ORDER BY v.w COLLATE de FETCH FIRST 1 ROWS ONLY"));

        // rules of the database by their name
        $name = $this->db()->family() === 'mysql' ? 'utf8mb4_bin' : 'C';
        $v = new Values(['w' => 'b'], ['w' => 'B'], ['w' => 'a']);
        $rows = (new Rows())->from($v)->orderBy($v->getString('w')->collate($name));
        self::assertSame(['B', 'a', 'b'], array_column($this->db()->fetchAll($rows->select(['w' => $v->getString('w')])), 'w'));

        // rules of one's own
        $make = new CreateCollation('q_natural', Language::English, numeric: true, ignoreCase: true);
        $written = Sql::statement("CREATE COLLATION q_natural (provider = icu, locale = 'en-u-kn-true-ks-level2', deterministic = false)");
        self::assertEquals($make, $written);

        if ($this->db()->family() === 'mysql') {
            try {
                $this->db()->compile($make);
                self::fail('MySQL has made rules');
            } catch (\EugeneErg\Preparer\Exception\PlacementException $e) {
                self::assertStringContainsString('files of the server', $e->getMessage());
            }
        } else {
            $this->db()->execute(new DropCollation('q_natural', ifExists: true));
            $this->db()->execute($make);
            self::assertSame('a2', $one("SELECT MIN(v.w COLLATE \"q_natural\") AS x FROM (VALUES ('a10'), ('a2')) v (w)"));
            self::assertTrue($one("SELECT 'Anna' COLLATE \"q_natural\" = 'anna' AS x"));
            $this->db()->execute(Sql::statement('DROP COLLATION q_natural'));

            foreach (['é' => [false, true, true], 'E' => [true, false, true]] as $letter => $equal) {
                foreach ([[true, false], [false, true], [true, true]] as $i => [$case, $accents]) {
                    $this->db()->execute(new CreateCollation('q_natural', Language::French, ignoreCase: $case, ignoreAccents: $accents));
                    self::assertSame($equal[$i], $one("SELECT 'e' COLLATE \"q_natural\" = '$letter' AS x"), $letter . $i);
                    $this->db()->execute(new DropCollation('q_natural'));
                }
            }
        }

        foreach (["CREATE COLLATION x (provider = icu, locale = 'en-u-ka-shifted')" => 'CREATE COLLATION is of a language', "CREATE COLLATION x (locale = 'en-u-ks-level2')" => 'deterministic = false goes with'] as $sql => $message) {
            try {
                Sql::statement($sql);
                self::fail($sql);
            } catch (\EugeneErg\Preparer\Syntax\SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        foreach (['SELECT 5 COLLATE sv AS x' => 'COLLATE is of a text', "SELECT 'a' COLLATE klingon AS x" => 'no language known here'] as $sql => $message) {
            try {
                $one($sql);
                self::fail($sql);
            } catch (\EugeneErg\Preparer\Syntax\SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    #[TestDox('LIMIT and OFFSET given when the query is run, or in the bindings')]
    public function testCountedByParam(): void
    {
        $s = self::staff(); // salaries 50, 30, 10, 30, 20
        $n = Sql::param('n', SqlType::Integer);
        $ids = fn (Statement $q, array $bind = []): array => array_column($this->db()->fetchAll($q, $bind), 'id');
        $page = (new Rows(limit: $n, offset: Sql::param('from')))->from($s)->where($s->salary->greater(Sql::param('least', SqlType::Integer)))->orderBy($s->id)->select(['id' => $s->id]);
        self::assertSame([[1, 2], [4]], [$ids($page, ['n' => 2, 'from' => 0, 'least' => 20]), $ids($page, ['n' => 5, 'from' => 2, 'least' => 20])]);

        self::assertSame([3, 4], $ids(Sql::select("SELECT id FROM {$s} ORDER BY id LIMIT :n OFFSET :from"), ['n' => 2, 'from' => 2]));
        self::assertSame([3, 4], $ids(Sql::select("SELECT id FROM {$s} ORDER BY id LIMIT :n OFFSET :from", ['n' => 2, 'from' => '2'])));
        self::assertSame([4, 5], $ids(Sql::select("SELECT id FROM {$s} ORDER BY id OFFSET :from ROWS"), ['from' => 3]));
        self::assertSame([1], $ids(Sql::select("SELECT id FROM {$s} ORDER BY id LIMIT {$n}"), ['n' => 1]));
        self::assertSame([3, 5], $ids(Sql::select("SELECT x.id AS id FROM (FROM {$s} ORDER BY salary LIMIT :n) x ORDER BY id"), ['n' => 2]));

        // with those equal to the last, where the database has it and where it is counted
        $ties = "SELECT id FROM {$s} WHERE salary < :most ORDER BY salary DESC OFFSET :from ROWS FETCH FIRST :n ROWS WITH TIES";
        $sorted = static function (array $ids): array {
            sort($ids);

            return $ids;
        };

        foreach ([null, $this->older()] as $compiler) {
            $query = Sql::select($ties); // @phpstan-ignore preparer.sqlNotLiteral (made above)
            $run = fn (array $bind): array => $sorted(array_column($this->db()->fetchAll($compiler === null ? $query : $compiler->compile($query), $bind), 'id'));
            self::assertSame([[2, 4], [5], [3, 5]], [$run(['most' => 50, 'from' => 0, 'n' => 1]), $run(['most' => 50, 'from' => 2, 'n' => 1]), $run(['most' => 50, 'from' => 2, 'n' => 2])]);
        }

        $this->db()->execute(Sql::delete("DELETE FROM {$s} WHERE salary > 0 ORDER BY id LIMIT :n"), ['n' => 2]);
        self::assertSame([3, 4, 5], $ids(new SelectQuery(['id' => $s->id], (new Rows())->from($s)->orderBy($s->id))));
        $this->db()->execute((new Rows(limit: $n))->from($s)->delete($s), ['n' => 1]);
        self::assertCount(2, $ids(new SelectQuery(['id' => $s->id], $s)));

        foreach ([
            static fn () => new Rows(limit: -1), static fn () => new Rows(limit: $s->id), static fn () => Sql::select("SELECT id FROM {$s} LIMIT :n", ['n' => 'two']),
            static fn () => Sql::select("SELECT id FROM {$s} LIMIT {$s->id}"),
        ] as $wrong) {
            try {
                $wrong();
                self::fail('A wrong number of rows');
            } catch (\LogicException $e) {
                self::assertStringContainsString('A number of rows is 0 or more', $e->getMessage());
            }
        }
    }

    #[TestDox('A number keeps all its digits, given as text, in a string of SQL, as a float')]
    public function testLongNumbers(): void
    {
        $t = new Table('q_long', columns: ['id' => Column::integer()->notNull(), 'total' => Column::decimal(30, 2)->nullable()]);
        $db = $this->db();
        $db->execute(new DropTable([$t], ifExists: true));
        $db->execute(new CreateTable($t));
        $db->execute(Sql::insert("INSERT INTO {$t} (id, total) VALUES (1, 1.5), (2, 12345678901234567.01), (3, 12345678901234567.02)"));
        $db->execute((new Rows())->insert($t, ['id' => 4, 'total' => 1234567890123.45]));
        $ids = fn (\EugeneErg\Preparer\Type\BooleanType $where): array => array_column($db->fetchAll((new Rows())->from($t)->where($where)->orderBy($t->id)->select(['id' => $t->id])), 'id');
        $long = '12345678901234567.01';

        self::assertSame([3], $ids($t->total->greater($long)));
        self::assertSame([2, 3], $ids($t->total->greaterOrEquals($long)));
        self::assertSame([1, 4], $ids($t->total->less($long)));
        self::assertSame([1, 2, 4], $ids($t->total->lessOrEquals($long)));
        self::assertSame([2], $ids($t->total->equals($long)));
        self::assertSame([2], $ids($t->total->in($long, '7')));
        self::assertSame([4], $ids($t->total->equals(1234567890123.45)));
        self::assertSame([1, 2], $ids($t->id->less('2.5')));
        self::assertSame([3], $ids(Sql::condition("{$t->total} > 12345678901234567.01")));
        self::assertSame([3], $ids(Sql::condition("{$t->total} > '12345678901234567.01'")));
        self::assertSame([3], $ids(Sql::condition("{$t->total} IN ('12345678901234567.02') AND {$t->total} BETWEEN '12345678901234567.02' AND 99999999999999999999")));
        self::assertSame([2], $ids(Sql::condition("({$t->id}, {$t->total}) = ('2', '12345678901234567.01')")));

        self::assertSame(
            ['a' => '12345678901234567.03', 'b' => '12345678901234567.03', 'c' => '12345678901234567.05', 'd' => '12345678901234567.1'],
            $db->fetchAll((new Rows())->from($t)->where($t->id->equals(2))->select([
                'a' => $t->total->plus('0.02'), 'b' => Sql::expr("{$t->total} + '0.02'"), 'c' => Sql::expr("GREATEST({$t->total}, '12345678901234567.05')"),
                'd' => Sql::expr('ROUND(12345678901234567.05, 1)'),
            ]))[0],
        );
        self::assertSame([0, 1], array_map(static fn (array $r): int => (int) ($r['a'] > 3), $db->fetchAll(Sql::select('SELECT v.a AS a FROM (VALUES (12), (2.5)) v(a) ORDER BY a'))));
        $db->execute(new DropTable([$t]));

        foreach (['abc', '', ' 5 ', '1,5', '0x1A'] as $wrong) {
            try {
                $t->total->greater($wrong);
                self::fail($wrong);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('where a number is wanted', $e->getMessage());
            }
        }

        $this->expectExceptionMessage("'abc' stands where a number is wanted: a number is written '12.50'. At line 1");
        Sql::condition("{$t->total} > 'abc'");
    }

    #[TestDox('What is made of an expression in GROUP BY, wherever it stands')]
    public function testMadeOfKeys(): void
    {
        $s = self::staff();
        $key = $s->salary->plus(10); // salaries 50, 30, 10, 30, 20
        $made = (new Rows())->from($s)->groupBy($key);
        self::assertSame([['x' => 40, 'n' => 1], ['x' => 60, 'n' => 1], ['x' => 80, 'n' => 2], ['x' => 120, 'n' => 1]], $this->db()->fetchAll($made->orderBy($key)->select(['x' => $key->times(2), 'n' => $made->count()])));

        foreach ([
            'SELECT s.salary + 10 AS a, s.salary + 10 AS b FROM %s s WHERE s.id < 3 GROUP BY s.salary + 10 ORDER BY a' => [[40, 40], [60, 60]],
            'SELECT COUNT(*) AS n FROM %s s GROUP BY s.salary + 10 ORDER BY s.salary + 10' => [[1], [1], [2], [1]],
            'SELECT COUNT(*) AS n FROM %s s GROUP BY s.salary + 10 ORDER BY (s.salary + 10) * -1' => [[1], [2], [1], [1]],
            'SELECT COUNT(*) AS n FROM %s s GROUP BY s.salary + 10 HAVING (s.salary + 10) * 2 = 80' => [[2]],
            'SELECT COUNT(*) AS n FROM %s s GROUP BY s.salary > 20 HAVING s.salary > 20' => [[3]],
            'SELECT (s.salary + 10) * 2 AS x FROM %s s GROUP BY s.salary + 10 HAVING COUNT(*) > 1' => [[80]],
            'SELECT (s.salary + 10) * 2 AS x, SUM((s.salary + 10) * s.id) AS w FROM %s s WHERE s.id > 1 GROUP BY s.salary + 10 ORDER BY x' => [[40, '60'], [60, '150'], [80, '240']],
            'SELECT (s.salary + 10) * 2 AS x, COUNT(b.id) AS n FROM %s s LEFT JOIN %s b ON b.id = s.boss_id GROUP BY s.salary + 10 ORDER BY x' => [[40, 1], [60, 1], [80, 2], [120, 0]],
            'SELECT (s.salary + 10) * 2 AS x, RANK() OVER (ORDER BY (s.salary + 10) * 3 DESC) AS r FROM %s s GROUP BY s.salary + 10 ORDER BY x' => [[40, 4], [60, 3], [80, 2], [120, 1]],
            'SELECT (s.salary + 10) * 2 AS x, COUNT(*) AS n FROM %s s WHERE s.salary > 20 GROUP BY ROLLUP (s.salary + 10) ORDER BY n' => [[120, 1], [80, 2], [null, 3]],
            'SELECT COUNT(*) AS n FROM %s s GROUP BY ROLLUP (s.salary + 10) HAVING (s.salary + 10) * 2 = 80 OR COUNT(*) = 5 ORDER BY n' => [[2], [5]],
            'SELECT (s.salary + 10) * 2 AS x, s.team || \'1\' AS t, COUNT(*) AS n, GROUPING(s.salary + 10) AS g FROM %s s WHERE s.id < 3 GROUP BY CUBE (s.salary + 10, s.team) HAVING COUNT(*) > 1 ORDER BY t NULLS LAST'
                => [[null, 'a1', 2, 1], [null, null, 2, 1]],
            'SELECT s.name AS name, o.sum(o.salary) AS paid FROM %s s CORRELATE %s o ON o.boss_id + 1 = s.id + 1 WHERE s.id < 3 ORDER BY s.id' => [['Boss', '60'], ['Dev', '10']],
        ] as $sql => $expected) {
            $staff = self::staff();
            $rows = $this->db()->fetchAll(Sql::select(sprintf($sql, $staff, $staff->copy()))); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
            self::assertSame($expected, array_map(array_values(...), $rows), $sql);
        }

        // nothing is made of the key: as it was
        $plain = (new Rows())->from($s)->groupBy($key)->select(['k' => $key]);
        self::assertStringNotContainsString('(SELECT', $this->db()->compile($plain)->sql);
    }

    #[TestDox('A list is of the whole query: attached rows are asked by some() and by aggregates')]
    public function testRowsHaveValue(): void
    {
        [$s, $all] = [self::staff(), self::staff()];
        $q = (new Rows())->from($s);
        $rows = $q->correlate($all);
        $q->where($rows->some($all->boss_id->equals($s->id)->and($all->salary->less(30))))->orderBy($s->id);
        self::assertSame(['Dev', 'Ops'], array_column($this->db()->fetchAll(new SelectQuery(['name' => $s->name], $q)), 'name'));

        [$s, $all] = [self::staff(), self::staff()];
        $q = (new Rows())->from($s);
        $rows = $q->correlate($all);
        self::assertSame([['name' => 'Boss']], $this->db()->fetchAll(new SelectQuery(['name' => $s->name], $q->where($s->salary->greater($rows->avg($all->salary)->plus(10))))));

        [$s, $all] = [self::staff(), self::staff()];
        $q = (new Rows())->from($s);
        $q->correlate($all);
        $this->expectExceptionMessage('in() takes values. Whether attached rows have one: $orders->some(');
        $this->db()->fetchAll(new SelectQuery(['name' => $s->name], $q->where($s->id->in($all->boss_id))));
    }

    #[TestDox('IN of a list of no values is false, NOT of it is true, for a NULL too')]
    public function testInNothing(): void
    {
        $s = self::staff();
        $count = fn (\EugeneErg\Preparer\Type\BooleanType $where): int => count($this->db()->fetchAll(new SelectQuery(['id' => $s->id], (new Rows())->from($s)->where($where))));

        self::assertSame(0, $count($s->boss_id->in(...[])));
        self::assertSame(5, $count($s->boss_id->in(...[])->not()));
        self::assertSame(1, $count($s->boss_id->in()->or($s->name->equals('QA'))));
        self::assertSame(0, $count(Sql::row($s->team, $s->salary)->in()));
        self::assertSame(5, $count(Sql::row($s->team, $s->salary)->in()->not()));
        $this->db()->execute((new Rows())->from($s)->where($s->id->in(...[]))->delete($s));
        self::assertCount(5, $this->db()->fetchAll(Sql::select("SELECT id FROM {$s} WHERE {$s->id->in()} OR id > 0")));
    }

    #[TestDox('WINDOW w AS (…): one window named for several functions, and others standing on it')]
    public function testNamedWindows(): void
    {
        $s = self::staff();
        self::assertEquals(
            [
                ['name' => 'Boss', 'place' => 1, 'team' => 90, 'running' => 50],
                ['name' => 'Dev', 'place' => 2, 'team' => 90, 'running' => 80],
                ['name' => 'Jr', 'place' => 3, 'team' => 90, 'running' => 90],
                ['name' => 'Ops', 'place' => 1, 'team' => 50, 'running' => 30],
                ['name' => 'QA', 'place' => 2, 'team' => 50, 'running' => 50],
            ],
            $this->db()->fetchAll(Sql::select(<<<SQL
                SELECT name, RANK() OVER dear place, SUM(salary) OVER mates team, SUM(salary) OVER (dear ROWS UNBOUNDED PRECEDING) running
                FROM {$s}
                WINDOW mates AS (PARTITION BY team), dear AS (mates ORDER BY salary DESC)
                ORDER BY id
                SQL)),
        );
    }

    #[TestDox('WITH TIES: the first rows and all equal to the last of them')]
    public function testWithTies(): void
    {
        $s = self::staff();

        foreach ([null, $this->older()] as $compiler) {
            $db = new Connection($this->pdo ?? throw new \LogicException('No PDO.'), $compiler);
            $names = static function (SelectQuery $q) use ($db): array {
                $names = array_column($db->fetchAll($q), 'name');
                sort($names);

                return $names;
            };

            self::assertSame(['Boss', 'Dev', 'Ops'], $names(Sql::select("SELECT name FROM {$s} ORDER BY salary DESC FETCH FIRST 2 ROWS WITH TIES")));
            self::assertSame(['Boss', 'Dev', 'Ops'], $names(new SelectQuery(['name' => $s->name], (new Rows(limit: 2, ties: true))->from($s)->orderBy($s->salary, desc: true))));
            self::assertSame(['Dev', 'Ops'], $names(Sql::select("SELECT name FROM {$s} ORDER BY salary DESC OFFSET 1 ROWS FETCH FIRST 1 ROWS WITH TIES")));
            self::assertCount(1, $names(Sql::select("SELECT name FROM {$s} ORDER BY salary DESC OFFSET 2 ROWS FETCH FIRST 1 ROWS WITH TIES")));
            self::assertSame([], $names(Sql::select("SELECT name FROM {$s} ORDER BY salary FETCH FIRST 0 ROWS WITH TIES")));
            self::assertSame([50, 30], array_column($db->fetchAll(Sql::select("SELECT DISTINCT salary FROM {$s} ORDER BY salary DESC FETCH FIRST 2 ROWS WITH TIES")), 'salary'));
            self::assertSame([51, 31, 31], array_column($db->fetchAll(Sql::select("SELECT salary + 1 more FROM {$s} ORDER BY more DESC FETCH FIRST 2 ROWS WITH TIES")), 'more'));
            self::assertSame(['a', 'b'], array_column($db->fetchAll(Sql::select("SELECT DISTINCT ON (team) team FROM {$s} ORDER BY team, salary FETCH FIRST 2 ROWS WITH TIES")), 'team'));
            // FETCH FIRST 1 ROWS WITH TIES is not one row: counted, joined, read twice
            self::assertSame(
                [['team' => 'a', 'n' => 1], ['team' => 'b', 'n' => 1]],
                $db->fetchAll(Sql::select("SELECT t.team, x.count() n FROM (FROM {$s} GROUP BY team) t CORRELATE (FROM {$s->copy()} x WHERE x.team = t.team ORDER BY x.salary DESC FETCH FIRST 1 ROWS WITH TIES) x ORDER BY t.team")),
            );
            self::assertSame(['Dev', 'Ops'], $names(Sql::select("SELECT a.name FROM (FROM {$s} WHERE salary = 30 GROUP BY salary) t JOIN (FROM {$s->copy()} a WHERE a.salary = t.salary ORDER BY a.salary FETCH FIRST 1 ROWS WITH TIES) a")));
        }
    }

    #[TestDox('(VALUES …) AS v (a, b): rows written in the query; a column is typed by all its cells, not the first')]
    public function testRowsInFrom(): void
    {
        $staff = self::staff();
        $all = fn (SelectQuery $q): array => $this->db()->fetchAll($q);

        self::assertSame(
            [['name' => 'Dev', 'bonus' => 50], ['name' => 'Boss', 'bonus' => 100]],
            $all(Sql::select("SELECT s.name, v.bonus FROM {$staff} s JOIN (VALUES ('Boss', 100), ('Dev', :bonus)) AS v (name, bonus) USING (name) ORDER BY bonus", ['bonus' => 50])),
        );
        self::assertSame(
            [['name' => 'Boss'], ['name' => 'QA']],
            $all(Sql::select("SELECT s.name FROM {$staff} s CORRELATE (VALUES ('QA'), ('Boss')) v (n) WHERE s.name IN v.n ORDER BY s.name")),
        );
        // NULL first says nothing: 9 before 10, not '10' before '9'
        self::assertSame([['b' => 10], ['b' => 11], ['b' => null]], $all(Sql::select('SELECT a + 1 b FROM (VALUES (NULL), (10), (9)) v (a) ORDER BY a')));
        self::assertSame([['a' => 1], ['a' => 3000000000]], $all(Sql::select('SELECT * FROM (VALUES (1), (3000000000)) v (a) ORDER BY a')));
        self::assertEquals([1.5, 2.0], array_column($all(Sql::select('SELECT a FROM (VALUES (2), (1.5)) v (a) ORDER BY a')), 'a'));
        self::assertSame([['a' => [1, 2]], ['a' => [3]]], $all(Sql::select('SELECT a FROM (VALUES (ARRAY[1, 2]), (ARRAY[3])) v (a)')));
    }

    #[TestDox('A query is rows without a list: select() leaves it as it was, two lists are of the same rows, also in one union')]
    public function testSelections(): void
    {
        $staff = self::staff();
        $high = (new Rows())->from($staff)->where($staff->salary->greaterOrEquals(30));
        $names = new SelectQuery(['name' => $staff->name], $high->orderBy($staff->id));
        $total = new SelectQuery(['n' => $high->count(), 'sum' => $high->sum($staff->salary)], $high);

        self::assertSame([['name' => 'Boss'], ['name' => 'Dev'], ['name' => 'Ops']], $this->db()->fetchAll($names));
        self::assertSame(['id'], array_keys((new SelectQuery(['id' => $staff->id], $high))->getSelect()));
        self::assertInstanceOf(SelectQuery::class, $total);

        $staff = self::staff();
        $high = (new Rows())->from($staff)->where($staff->salary->greaterOrEquals(30));
        $copy = $high->copy();
        $union = new Union(
            false,
            new SelectQuery(['v' => $staff->id], $high),
            new SelectQuery(['v' => $high->max($staff->salary)], $high),
            new SelectQuery(['v' => $copy->count()], $copy),
            new SelectQuery(['v' => $copy->of($staff)->id->times(100)], $copy),
        );
        $all = $this->db()->fetchAll(new SelectQuery($union->all(), (new Rows())->from($union)->orderBy($union->getInteger('v'))));
        self::assertSame([1, 2, 3, 4, 50, 100, 200, 400], array_column($all, 'v'));

        $staff = self::staff();
        $high = (new Rows())->from($staff)->where($staff->salary->greater(30));
        $everybody = self::staff();
        self::assertSame([['name' => 'Boss']], $this->db()->fetchAll(new SelectQuery(['name' => $everybody->name], (new Rows())->from($everybody)->where($high->some($staff->id->equals($everybody->id))))));

        $rows = Sql::rows("FROM {$staff} s WHERE s.salary < :max", ['max' => 30]);
        self::assertSame(['n' => 2], $this->db()->fetchOne(new SelectQuery(['n' => $rows->count()], $rows)));
        self::assertSame([['name' => 'Jr'], ['name' => 'QA']], $this->db()->fetchAll(Sql::select("SELECT x.name FROM {$rows} x ORDER BY x.id")));
    }

    #[TestDox('The rows of a query are changed: the ones it shows, each once; where a row of it is no one row of the table it is refused')]
    public function testChangedRows(): void
    {
        $team = new Table('query_teams', columns: ['name' => Column::varchar(10)->primaryKey(), 'closed' => Column::boolean()]);
        $staff = self::staff();
        $this->db()->execute(new DropTable([$team], ifExists: true));
        $this->db()->execute(new CreateTable($team));
        $this->db()->execute(Sql::insert("INSERT INTO {$team} (name, closed) VALUES ('a', false), ('b', true)"));
        $names = fn (Rows $of): array => array_column($this->db()->fetchAll(new SelectQuery(['name' => $staff->name], $of)), 'name');

        $this->db()->begin();

        try {
            $closed = (new Rows())->from($team)->from($staff, $staff->team->equals($team->name))->where($team->closed)->orderBy($staff->id);
            self::assertSame(['Ops', 'QA'], $names($closed));
            self::assertSame(2, $this->db()->execute($closed->update($staff, ['name' => $staff->name->concat('!')])));
            self::assertSame(['Ops!', 'QA!'], $names($closed));

            $rich = (new Rows(limit: 2))->from($staff)->orderBy($staff->salary, desc: true)->orderBy($staff->id);
            self::assertSame(['Boss', 'Dev'], $names($rich));
            self::assertSame(2, $this->db()->execute(new DeleteQuery($staff, $rich)));
            self::assertSame(['Jr', 'Ops!', 'QA!'], $names((new Rows())->from($staff)->orderBy($staff->id)));

            $rows = Sql::rows("FROM {$staff} s WHERE s.team = 'b'");
            self::assertSame(2, $this->db()->execute(new DeleteQuery($staff, $rows)));
            self::assertSame(['Jr'], $names((new Rows())->from($staff)));
        } finally {
            $this->db()->rollBack();
            $this->db()->execute(new DropTable([$team]));
        }

        $counted = (new Rows())->from($staff);

        foreach ([
            'it is grouped' => (new Rows())->from($staff)->groupBy($staff->team),
            'row of it is of several' => $counted->where($counted->count()->greater(1)),
            'DISTINCT' => (new Rows(distinct: true))->from($staff),
            'no offset' => (new Rows(offset: 1))->from($staff),
            'rows of the join' => (new Rows(limit: 1))->from($staff)->from($team),
            'may have no row' => (new Rows())->from($team)->from($staff, $staff->team->equals($team->name), JoinType::Left),
            'not in its own from()' => (new Rows())->from((new Rows())->from($staff)),
            'a copy' => (new Rows())->from($staff)->copy(),
            'locks its rows by itself' => (new Rows())->from($staff)->lock(),
        ] as $message => $rows) {
            try {
                self::fail($message . ': ' . (new DeleteQuery($staff, $rows))::class);
            } catch (\LogicException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    #[TestDox('Rows are inserted in their order: the numbers the database gives go by it; one row of a count')]
    public function testInsertInOrder(): void
    {
        $db = $this->db();
        $s = self::staff();
        $t = new Table('ordered', columns: ['id' => Column::integer()->identity()->primaryKey(), 'name' => Column::text()]);
        $db->execute(new \EugeneErg\Preparer\Ddl\DropTable([$t], ifExists: true));
        $db->execute(new \EugeneErg\Preparer\Ddl\CreateTable($t));
        $names = static fn (Rows $rows): array => array_column($db->fetchAll($rows->select(['name' => $s->name])), 'name');
        $made = static fn (): array => array_column($db->fetchAll((new Rows())->from($t)->orderBy($t->id)->select(['name' => $t->name])), 'name');

        foreach ([(new Rows())->from($s)->orderBy($s->name, desc: true), (new Rows())->from($s)->orderBy($s->name), (new Rows(limit: 2))->from($s)->orderBy($s->name, desc: true)] as $rows) {
            $db->execute(new DeleteQuery($t));
            $db->execute($rows->insert($t, ['name' => $s->name]));
            self::assertSame($names($rows), $made());
        }

        $db->execute(new DeleteQuery($t));
        $all = (new Rows())->from($s);
        $db->execute($all->insert($t, ['name' => $all->count()->toString()]));
        self::assertSame(['5'], $made());
        $db->execute(new \EugeneErg\Preparer\Ddl\DropTable([$t]));
    }

    #[TestDox('What has no list is not run, and what has one is no source: said when it is written')]
    public function testListIsOutside(): void
    {
        $staff = self::staff();
        $list = new SelectQuery(['id' => $staff->id], (new Rows())->from($staff));

        foreach ([
            'Which columns' => static fn () => Sql::select('FROM staff s'),
            'needs no SELECT' => static fn () => Sql::rows('SELECT s.id FROM staff s'),
            'not a source' => static fn () => Sql::select("SELECT x.id FROM {$list} x"),
            'needs at least one column' => static fn () => new UpdateQuery($staff, new SelectQuery([], $staff)),
            'the table is not in its own from()' => static fn () => new UpdateQuery($staff, new SelectQuery(['id' => Sql::value(1)])),
            'Which columns take what' => static fn () => (new Rows())->from($staff)->insert($staff, []),
        ] as $message => $wrong) {
            try {
                $wrong();
                self::fail($message);
            } catch (\EugeneErg\Preparer\Syntax\SyntaxException|\LogicException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    #[TestDox('A query read twice (copy) through one WITH; WITH RECURSIVE: the chain of bosses')]
    public function testCte(): void
    {
        $staff = self::staff();
        $teams = (new Rows())->from($staff)->groupBy($staff->team);
        $other = $teams->copy();
        $otherStaff = $other->of($staff);
        $query = new SelectQuery(['team' => $staff->team, 'other' => $otherStaff->team, 'diff' => $teams->count()->minus($other->count())], (new Rows())->from($teams)
            ->from($other, $otherStaff->team->notEquals($staff->team))
            ->orderBy($staff->team));
        self::assertSame(
            [['team' => 'a', 'other' => 'b', 'diff' => 1], ['team' => 'b', 'other' => 'a', 'diff' => -1]],
            $this->db()->fetchAll($query),
        );

        $staff = self::staff();
        $chain = Recursive::of(
            new SelectQuery(['id' => $staff->id, 'boss_id' => $staff->boss_id, 'depth' => Sql::value(0)], (new Rows())->from($staff)->where($staff->name->equals('Jr'))),
            static function (Recursive $chain): SelectQuery {
                $boss = self::staff();

                return new SelectQuery(['depth' => $chain->getInteger('depth')->plus(1), 'id' => $boss->id, 'boss_id' => $boss->boss_id], (new Rows())->from($boss)->from($chain, $boss->id->equals($chain->getInteger('boss_id'))));
            },
        );
        $query = new SelectQuery(['id' => $chain->getInteger('id'), 'depth' => $chain->getInteger('depth')], (new Rows())->from($chain)
            ->orderBy($chain->getInteger('depth')));
        self::assertSame([['id' => 3, 'depth' => 0], ['id' => 2, 'depth' => 1], ['id' => 1, 'depth' => 2]], $this->db()->fetchAll($query));
    }

    #[TestDox('CYCLE and SEARCH: a row met again is marked and is the last there; branch after branch, level after level')]
    public function testTrees(): void
    {
        $s = self::staff();
        $this->db()->execute(Sql::insert("INSERT INTO {$s} (name, boss_id, team, salary) VALUES ('q1', 1, 'c', -7), ('q2', 6, 'c', 5), ('q10', 7, 'c', 100)"));
        $this->db()->execute(Sql::update("UPDATE {$s} SET boss_id = 8 WHERE id = 6")); // 6 → 7 → 8 → 6

        $tree = static function (string $key, bool $distinct = false): Recursive {
            $top = self::staff();
            $of = static fn (Table $t): array => ['id' => $t->getInteger('id'), 'name' => $t->getString('name'), 'salary' => $t->getInteger('salary'), 'boss_id' => $t->getInteger('boss_id')];

            return Recursive::of(
                (new Rows())->from($top)->where($top->id->in(1, 6))->select($of($top)),
                static function (Recursive $tree) use ($of): SelectQuery {
                    $under = self::staff();

                    return (new Rows())->from($under)->from($tree, $under->boss_id->equals($tree->getInteger('id')))->select($of($under));
                },
                $distinct,
                cycle: explode(' ', $key),
            );
        };
        $string = static function (string $end) use ($s): SelectQuery {
            $sql = "WITH RECURSIVE tree AS (SELECT t.id, t.name, t.salary FROM {$s} t WHERE t.id IN (1, 6)
                UNION ALL SELECT c.id, c.name, c.salary FROM {$s} c JOIN tree ON c.boss_id = tree.id) ";

            return Sql::select($sql . $end); // @phpstan-ignore preparer.sqlNotLiteral (made above)
        };

        foreach ([null, $this->older()] as $compiler) {
            $db = new Connection($this->pdo ?? self::fail(), $compiler);
            $ids = static fn (SelectQuery $q): array => array_column($db->fetchAll($q), 'id');

            $t = $tree('id');
            $read = (new Rows())->from($t)->orderBy($t->getInteger('id'))->orderBy($t->looped())->select(['id' => $t->id, 'again' => $t->looped()]);
            self::assertSame(
                [[1, false], [2, false], [3, false], [4, false], [5, false], [6, false], [6, true], [7, false], [8, false]],
                array_map(array_values(...), $db->fetchAll($read)),
            );

            // NULL is a value here as any other: the boss of 1; UNION tells the ways apart too
            $t = $tree('boss_id name', true);
            self::assertSame([1, 2, 3, 4, 5, 6, 7, 8], $ids((new Rows())->from($t)->where($t->looped()->not())->orderBy($t->getInteger('id'))->select(['id' => $t->id])));

            $t = $tree('id');
            $rows = static fn (): Rows => (new Rows())->from($t)->where($t->looped()->not());
            self::assertSame([1, 2, 3, 4, 5, 6, 7, 8], $ids($rows()->orderBy($t->depthFirst('name'))->select(['id' => $t->id])));
            self::assertSame([6, 1, 7, 2, 4, 3, 5, 8], $ids($rows()->orderBy($t->breadthFirst('salary', 'id'))->select(['id' => $t->id])));
            self::assertSame([8, 7, 6, 5, 4, 3, 2, 1], $ids($rows()->orderBy($t->depthFirst('id'), desc: true)->select(['id' => $t->id])));

            // two orders of one tree
            $rows = $rows();
            $w = $rows->window()->orderBy($t->breadthFirst('id'));
            self::assertSame(
                [[1, 1], [2, 3], [3, 6], [4, 4], [5, 7], [6, 2], [7, 5], [8, 8]],
                array_map(array_values(...), $db->fetchAll((new Rows())->from($rows)->orderBy($t->depthFirst('id'))->select(['id' => $t->id, 'n' => $w->rowNumber()]))),
            );

            self::assertSame([6, 1, 7, 2, 4, 3, 5, 8], $ids($string('SEARCH BREADTH FIRST BY salary, id SET ord CYCLE id SET met USING way
                SELECT tree.id FROM tree WHERE NOT met ORDER BY ord')));
        }
    }

    #[TestDox('A deep tree: keys of thousands of characters, different at the end only')]
    public function testDeepTree(): void
    {
        $t = new Table('q_deep', columns: ['id' => Column::integer()->primaryKey(), 'up' => Column::integer()->nullable(), 'name' => Column::varchar(50)->notNull()]);
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $rows = array_map(static fn (int $i): array => ['id' => $i, 'up' => $i === 1 ? null : $i - 1, 'name' => str_repeat('q', 40)], range(1, 100));

        foreach ([201 => 'c', 202 => 'a', 203 => 'd', 204 => 'b'] as $id => $name) {
            $rows[] = ['id' => $id, 'up' => 100, 'name' => $name];
        }

        $this->db()->execute(new InsertQuery($t, new Values(...$rows)));

        foreach ([null, $this->older()] as $compiler) {
            $query = Sql::select("
                WITH RECURSIVE tree AS (SELECT t.id, t.name FROM {$t} t WHERE t.up IS NULL UNION ALL SELECT c.id, c.name FROM {$t} c JOIN tree ON c.up = tree.id)
                SEARCH DEPTH FIRST BY name SET ord
                SELECT tree.id FROM tree WHERE tree.id > 98 ORDER BY ord
            ");
            self::assertSame([99, 100, 202, 204, 201, 203], array_column((new Connection($this->pdo ?? self::fail(), $compiler))->fetchAll($query), 'id'));
        }
    }

    #[TestDox('A random draw: copy() draws again, reuse() reads the same draw')]
    public function testCopyAndReuse(): void
    {
        $draws = static function (bool $same): SelectQuery {
            $staff = self::staff();
            $draw = (new Rows(limit: 1))->from($staff)->orderBy(Sql::random());
            $again = $same ? $draw->reuse() : $draw->copy();

            return new SelectQuery(['a' => $staff->id, 'b' => $again->of($staff)->id], (new Rows())->from($draw)->from($again));
        };
        $differ = 0;

        for ($i = 0; $i < 40; ++$i) {
            $row = $this->db()->fetchOne($draws(true)) ?? [];
            self::assertSame($row['a'] ?? null, $row['b'] ?? false, 'reuse() read another draw');
            $row = $this->db()->fetchOne($draws(false)) ?? [];
            $differ += ($row['a'] ?? null) === ($row['b'] ?? null) ? 0 : 1;
        }

        self::assertGreaterThan(0, $differ, 'copy() never drew again in 40 tries of 1 out of 5');
    }

    #[TestDox('JSON_OBJECT, JSON_ARRAY, JSON_ARRAYAGG, JSON_OBJECTAGG: the same JSON from both databases')]
    public function testJsonBuilding(): void
    {
        $s = self::staff();
        $read = fn (SelectQuery $q): array => array_map(
            static fn (array $row): array => array_map(static fn (mixed $v): mixed => is_string($v) ? json_decode($v, true, flags: JSON_THROW_ON_ERROR) : $v, $row),
            $this->db()->fetchAll($q),
        );

        self::assertSame(
            [['j' => ['id' => 1, 'top' => true, 'boss' => null, 'tags' => ['x', 1.5], 'day' => '2026-01-02', 'name' => 'Boss'], 'k' => ['id' => 1]]],
            array_map(static function (array $row): array {
                self::assertIsArray($row['j']);
                $row['j'] = array_replace(['id' => null, 'top' => null, 'boss' => null, 'tags' => null, 'day' => null, 'name' => null], $row['j']); // the databases order keys their own way

                return $row;
            }, $read(Sql::select(<<<SQL
                SELECT JSON_OBJECT('id' VALUE id, 'top' VALUE boss_id IS NULL, 'boss' VALUE boss_id, 'tags' VALUE JSON_ARRAY('x', 1.5, NULL), 'day' VALUE DATE '2026-01-02', 'name' VALUE name) j,
                    JSON_OBJECT('id' VALUE id, 'boss' VALUE boss_id ABSENT ON NULL) k
                FROM {$s} WHERE id = 1
                SQL))),
        );
        // rows in an order; NULLs left out or kept; only some of the rows; no rows and nothing but NULLs
        self::assertSame(
            [
                ['all' => [1, 2, 3], 'dear' => ['Boss', 'Dev', 'Jr'], 'bosses' => [1, 2], 'kept' => [null, 1, 2], 'some' => ['Dev', 'Jr'], 'none' => null],
                ['all' => [4, 5], 'dear' => ['Ops', 'QA'], 'bosses' => [1, 4], 'kept' => [1, 4], 'some' => ['Ops', 'QA'], 'none' => null],
            ],
            $read(Sql::select(<<<SQL
                SELECT JSON_ARRAYAGG(id ORDER BY id) "all", JSON_ARRAYAGG(name ORDER BY salary DESC) dear, JSON_ARRAYAGG(boss_id ORDER BY id) bosses,
                    JSON_ARRAYAGG(boss_id ORDER BY id NULL ON NULL) kept, JSON_ARRAYAGG(name ORDER BY name) FILTER (WHERE boss_id IS NOT NULL) some,
                    JSON_ARRAYAGG(id) FILTER (WHERE id > 100) none
                FROM {$s} GROUP BY team ORDER BY team
                SQL)),
        );
        self::assertSame([['j' => []]], $read(Sql::select("SELECT JSON_ARRAYAGG(boss_id) j FROM {$s} WHERE id = 1")));
        self::assertEquals([['j' => ['Boss' => 50, 'Dev' => 30, 'Jr' => 10]]], $read(Sql::select("SELECT JSON_OBJECTAGG(name VALUE salary) j FROM {$s} WHERE team = 'a'")));
        // the rows of each row, whole
        self::assertEquals(
            [['name' => 'Boss', 'staff' => [['id' => 2, 'name' => 'Dev'], ['id' => 4, 'name' => 'Ops']]], ['name' => 'Jr', 'staff' => []]],
            array_map(
                static fn (array $row): array => ['name' => $row['name'], 'staff' => is_string($row['staff']) ? json_decode($row['staff'], true) : null],
                $this->db()->fetchAll(Sql::select("SELECT b.name, COALESCE(x.json_arrayagg(JSON_OBJECT('id' VALUE x.id, 'name' VALUE x.name)), JSON_ARRAY()) staff FROM {$s} b CORRELATE {$s->copy()} x ON x.boss_id = b.id WHERE b.name IN ('Boss', 'Jr') ORDER BY b.id")),
            ),
        );
        // the same in objects; digits a double would lose
        $q = (new Rows())->from($s)->where($s->team->equals('b'));
        self::assertEquals(
            [['j' => [['n' => 5, 't' => 'b'], ['n' => 4, 't' => 'b']]]],
            $read(new SelectQuery(['j' => $q->jsonArrayAgg(Sql::jsonObject(['n' => $s->id, 't' => $s->team]), [[$s->id, true]])], $q)),
        );
        $long = $this->db()->fetchAll(Sql::select("SELECT JSON_ARRAYAGG(CAST('12345678901234567890.0123456789' AS numeric) ORDER BY id) j FROM {$s} WHERE id = 1"))[0]['j'];
        self::assertIsString($long);
        self::assertStringContainsString('12345678901234567890.0123456789', $long);
    }

    #[TestDox('PERCENTILE_CONT, PERCENTILE_DISC, median(): in a group, with a filter, of the rows of each row, over no rows')]
    public function testPercentiles(): void
    {
        $s = self::staff();
        $all = fn (SelectQuery $q): array => $this->db()->fetchAll($q);

        // salaries: a — 10, 30, 50; b — 20, 30
        self::assertEquals(
            [['team' => 'a', 'middle' => 30, 'top' => 46, 'one' => 50, 'name' => 'Dev'], ['team' => 'b', 'middle' => 25, 'top' => 29, 'one' => 30, 'name' => 'Ops']],
            $all(Sql::select(<<<SQL
                SELECT team, PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY salary) middle, PERCENTILE_CONT(0.9) WITHIN GROUP (ORDER BY salary) top,
                    PERCENTILE_DISC(0.9) WITHIN GROUP (ORDER BY salary) one, PERCENTILE_DISC(0.5) WITHIN GROUP (ORDER BY name) name
                FROM {$s} GROUP BY team HAVING PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY salary) > 20 ORDER BY team
                SQL)),
        );
        $q = (new Rows())->from($s);
        self::assertEquals(
            [['m' => 30, 'low' => 20, 'high' => 40, 'few' => 20, 'none' => null]],
            $all(new SelectQuery([
                'm' => $q->median($s->salary),
                'low' => $q->percentileDisc($s->salary, 0.4),
                'high' => $q->percentileCont($s->salary, 0.125, desc: true),
                'few' => $q->median($s->salary, $s->salary->less(30)->and($s->salary->greater(10))),
                'none' => $q->median($s->salary, $s->salary->greater(100)),
            ], $q)),
        );
        self::assertEquals(
            [['name' => 'Boss', 'm' => 30, 'd' => 'Ops'], ['name' => 'Dev', 'm' => 10, 'd' => 'Jr'], ['name' => 'Jr', 'm' => null, 'd' => null]],
            $all(Sql::select("SELECT s.name, x.median(x.salary) m, x.percentile_disc(x.name, 1) d FROM {$s} s CORRELATE {$s->copy()} x ON x.boss_id = s.id WHERE s.team = 'a' ORDER BY s.id")),
        );
    }

    #[TestDox('MODE, CORR, COVAR: in a group, with a filter, of the rows of each row, over no rows')]
    public function testModeAndCorrelation(): void
    {
        $s = self::staff();
        // salaries: a — 10, 30, 50; b — 20, 30
        self::assertEquals([['often' => 30, 'team' => 'b', 'last' => 'a', 'none' => null]], $this->db()->fetchAll(Sql::select(<<<SQL
            SELECT MODE() WITHIN GROUP (ORDER BY salary) often, MODE() WITHIN GROUP (ORDER BY team) FILTER (WHERE salary < 30 AND team = 'b') team,
                MODE() WITHIN GROUP (ORDER BY team DESC) last, MODE() WITHIN GROUP (ORDER BY name) FILTER (WHERE id < 0) none
            FROM {$s}
            SQL)));
        self::assertEquals(
            [['name' => 'Boss', 'm' => 30], ['name' => 'Dev', 'm' => 10], ['name' => 'Jr', 'm' => null]],
            $this->db()->fetchAll(Sql::select("SELECT s.name, x.mode(x.salary) m FROM {$s} s CORRELATE {$s->copy()} x ON x.boss_id = s.id WHERE s.team = 'a' ORDER BY s.id")),
        );
        $q = (new Rows())->from($s);
        $up = $s->salary->times(3)->plus(7);
        $row = $this->db()->fetchAll(new SelectQuery([
            'up' => $q->corr($s->salary, $up),
            'down' => $q->corr($s->salary, Sql::value(0)->minus($s->salary)),
            'same' => $q->corr($s->salary, Sql::value(5)),
            'float' => $q->corr($s->salary->to(Column::float()), $up->to(Column::float())),
            'cov' => $q->covariance($s->salary, $up),
            'few' => $q->covariance($s->salary, $up, $s->salary->less(20)),
        ], $q))[0];
        self::assertNull($row['same']);
        self::assertNull($row['few']);
        // the variance of the sample is 220
        self::assertEqualsWithDelta(['up' => 1, 'down' => -1, 'float' => 1, 'cov' => 660], array_filter($row, static fn (mixed $v): bool => $v !== null), 1e-9);
    }

    #[TestDox('COUNT(DISTINCT a, b), ANY_VALUE, the statistics of all there is, and a line through points')]
    public function testMoreAggregates(): void
    {
        $db = $this->db();
        $t = new Table('agg_more', columns: [
            'g' => Column::integer(), 'a' => Column::varchar(10)->nullable(), 'b' => Column::integer()->nullable(), 'x' => Column::integer()->nullable(), 'y' => Column::decimal(10, 2)->nullable(), 'f' => Column::double()->nullable(),
            'at' => Column::timestamp()->nullable(), 'j' => Column::json(['n' => Column::integer()])->nullable(), 'l' => Column::array(Column::integer())->nullable(), 'ok' => Column::boolean()->nullable(), 'e' => Column::enum(['z', 'a'])->nullable(), 'u' => Column::uuid()->nullable(),
        ]);
        $db->execute(new DropTable([$t], ifExists: true));
        $db->execute(new CreateTable($t));
        $uuid = 'aaaaaaaa-0000-0000-0000-000000000001';
        $all = ['at' => new \DateTimeImmutable('2026-01-02 03:04:05'), 'j' => '{"n": 5}', 'l' => [1, 2], 'ok' => true, 'e' => 'a', 'u' => $uuid];

        foreach ([
            ['g' => 1], ['g' => 1, 'a' => 'p', 'b' => 1, 'x' => 1, 'y' => '3', 'f' => 1.0] + $all, ['g' => 1, 'a' => 'p', 'b' => 1, 'x' => 2, 'y' => '5', 'f' => 2.0], ['g' => 1, 'a' => 'p', 'b' => 2, 'x' => 3, 'y' => '7', 'f' => 3.0], ['g' => 1, 'a' => 'q', 'x' => 9],
            ['g' => 2, 'a' => 'q', 'b' => 1, 'x' => 4, 'y' => '1.5', 'f' => 4.0], ['g' => 2, 'a' => 'q', 'b' => 1, 'x' => 4, 'y' => '2.5', 'f' => 4.0], ['g' => 3],
        ] as $row) {
            $db->execute((new Rows())->insert($t, $row));
        }

        $q = (new Rows())->from($t);
        self::assertEquals(['pairs' => 3, 'some' => 2, 'one' => 2, 'three' => 5], $db->fetchOne($q->select([
            'pairs' => $q->count([$t->a, $t->b], distinct: true), 'some' => $q->count([$t->a, $t->b], distinct: true, filter: $t->g->equals(1)), 'one' => $q->count([$t->a], distinct: true),
            'three' => $q->count([$t->a, $t->b, $t->y], distinct: true),
        ])));
        self::assertEquals(['pairs' => 3, 'some' => 1, 'x' => 5], $db->fetchOne(Sql::select("SELECT COUNT(DISTINCT a, b) pairs, COUNT(DISTINCT a, b) FILTER (WHERE g = 2) some, COUNT(DISTINCT a, b, y) x FROM {$t}")));
        self::assertEquals([['g' => 1, 'n' => 2], ['g' => 2, 'n' => 1], ['g' => 3, 'n' => 0]], $db->fetchAll(Sql::select("SELECT g.g, x.count(DISTINCT x.a, x.b) n FROM (VALUES (1), (2), (3)) AS g (g) CORRELATE {$t} x ON x.g = g.g ORDER BY g.g")));

        // the first row has nothing, another one has it
        $one = (new Rows())->from($t)->where($t->g->equals(1));
        self::assertEquals(
            ['h' => 3, 'n' => 5, 'l' => [1, 2], 'second' => 2, 'ok' => true, 'e' => 'a', 'u' => $uuid, 'none' => null],
            $db->fetchOne($any = $one->select([
                'h' => $one->anyValue($t->at)->hour(), 'n' => $one->anyValue($t->j)->n, 'l' => $one->anyValue($t->l), 'second' => $one->anyValue($t->l)->at(2), 'ok' => $one->anyValue($t->ok), 'e' => $one->anyValue($t->e), 'u' => $one->anyValue($t->u),
                'none' => $one->anyValue($t->a, $t->b->greater(100)),
            ])),
        );
        self::assertEquals($db->fetchOne($any), (new Connection($this->pdo ?? self::fail(), $this->older()))->fetchOne($any)); // before PostgreSQL 16 there is none
        self::assertContains($db->fetchValue(Sql::select("SELECT ANY_VALUE(a) FILTER (WHERE b = 1) v FROM {$t}")), ['p', 'q']);

        // g = 1: y = 2x + 1 where both are; g = 2: x never changes
        $by = (new Rows())->from($t)->groupBy($t->g)->orderBy($t->g);
        $read = static fn (\EugeneErg\Preparer\Query\Regression $l): array => ['slope' => $l->slope(), 'intercept' => $l->intercept(), 'r2' => $l->r2(), 'n' => $l->count(), 'ax' => $l->averageX(), 'ay' => $l->averageY(), 'xx' => $l->sxx(), 'yy' => $l->syy(), 'xy' => $l->sxy()];
        $expected = [
            ['slope' => 2, 'intercept' => 1, 'r2' => 1, 'n' => 3, 'ax' => 2, 'ay' => 5, 'xx' => 2, 'yy' => 8, 'xy' => 4],
            ['slope' => null, 'intercept' => null, 'r2' => null, 'n' => 2, 'ax' => 4, 'ay' => 2, 'xx' => 0, 'yy' => 0.5, 'xy' => 0],
            ['slope' => null, 'intercept' => null, 'r2' => null, 'n' => 0, 'ax' => null, 'ay' => null, 'xx' => null, 'yy' => null, 'xy' => null],
        ];

        foreach ([$t->x, $t->f] as $x) {
            foreach ($db->fetchAll($by->select($read($by->regression($t->y, $x)))) as $i => $row) {
                foreach ($expected[$i] as $name => $value) {
                    $value === null ? self::assertNull($row[$name], "$i $name") : self::assertEqualsWithDelta($value, $row[$name], 1e-9, "$i $name");
                }
            }
        }

        // a level line, and points that are not on one
        self::assertEqualsWithDelta(['r' => 1, 's' => 0, 'part' => 0.75], $db->fetchOne(Sql::select(
            "SELECT REGR_R2(0 * v.x + 3, v.x) r, REGR_SLOPE(0 * v.x + 3, v.x) s, REGR_R2(v.y, v.x) part FROM (VALUES (1, 1), (2, 3), (3, 3)) AS v (x, y)",
        )), 1e-9);

        // of all there is: divided by n, not by n - 1; one value is enough
        $s = (new Rows())->from($t)->where($t->g->equals(1));
        self::assertEqualsWithDelta(
            ['vs' => 4, 'vp' => 8 / 3, 'ss' => 2, 'sp' => sqrt(8 / 3), 'cs' => 2, 'cp' => 4 / 3, 'zero' => 0],
            $db->fetchOne($s->select([
                'vs' => $s->variance($t->y), 'vp' => $s->variance($t->y, population: true), 'ss' => $s->stdDev($t->y), 'sp' => $s->stdDev($t->y, population: true),
                'cs' => $s->covariance($t->y, $t->x), 'cp' => $s->covariance($t->y, $t->x, population: true), 'zero' => $s->variance($t->y, $t->x->equals(1), population: true),
            ])),
            1e-9,
        );
        self::assertEqualsWithDelta(['v' => 8 / 3, 's' => sqrt(8 / 3), 'x' => 8 / 3], $db->fetchOne(Sql::select(
            "SELECT VAR_POP(t.y) v, STDDEV_POP(t.y) s, x.var_pop(x.y) x FROM (FROM {$t} WHERE g = 1) t CORRELATE {$t} x ON x.g = 1",
        )), 1e-9);
        $db->execute(new DropTable([$t]));

        foreach ([
            'COUNT takes one value' => "SELECT COUNT(a, b) n FROM {$t}",
            'SUM takes one value' => "SELECT SUM(x, b) n FROM {$t}",
            'takes fewer values' => "SELECT LISTAGG(a, ',', b) n FROM {$t}",
            'REGR_SLOPE(y, x)' => "SELECT REGR_SLOPE(x) n FROM {$t}",
        ] as $message => $sql) {
            try {
                Sql::select($sql); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
                self::fail($message);
            } catch (SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    #[TestDox('Of two aggregates over one column each query takes the one it asks for: another filter, fraction or separator is another value')]
    public function testAggregatesToldApart(): void
    {
        $s = self::staff();
        $team = (new Rows())->from($s)->groupBy($s->team);
        self::assertEquals([['all' => 90, 'big' => 80, 'middle' => 30, 'low' => 10, 'names' => 'Boss/Dev/Jr', 'list' => 'Boss,Dev,Jr'], ['all' => 50, 'big' => 30, 'middle' => 25, 'low' => 20, 'names' => 'Ops/QA', 'list' => 'Ops,QA']], $this->db()->fetchAll(new SelectQuery([
            'all' => $team->sum($s->salary),
            'big' => $team->sum($s->salary, filter: $s->salary->greater(20)),
            'middle' => $team->median($s->salary),
            'low' => $team->percentileCont($s->salary, 0),
            'names' => $team->stringAgg($s->name, '/', [$s->id]),
            'list' => $team->stringAgg($s->name, ',', [$s->id]),
        ], (new Rows())->from($team)->orderBy($s->team))));
    }

    #[TestDox('INTERSECT and EXCEPT, DISTINCT and ALL; MySQL before 8.0.31 by [NOT] EXISTS')]
    public function testSetOperators(): void
    {
        $part = static function (string $team): SelectQuery {
            $staff = self::staff();

            return new SelectQuery(['salary' => $staff->salary], (new Rows())->from($staff)->where($staff->team->equals($team)));
        };
        $read = function (Union $union, ?Compiler $compiler = null): array {
            $query = new SelectQuery(['salary' => $union->getInteger('salary')], (new Rows())->from($union)->orderBy($union->getInteger('salary')));

            return array_column((new Connection($this->pdo ?? throw new \LogicException('No PDO.'), $compiler))->fetchAll($query), 'salary');
        };

        foreach (array_filter([$this->older()]) + [-1 => null] as $compiler) {
            self::assertSame([30], $read(Union::intersect(true, $part('a'), $part('b')), $compiler));
            self::assertSame([10, 50], $read(Union::except(true, $part('a'), $part('b')), $compiler));
        }

        self::assertSame([30], $read(Union::intersect(false, $part('a'), $part('b'))));
        self::assertSame([20], $read(Union::except(false, $part('b'), $part('a'))));
    }

    #[TestDox('Windows: top earner per team, running total, previous value, share of the team')]
    public function testWindows(): void
    {
        $staff = self::staff();
        $ranked = (new Rows())->from($staff);
        $byTeam = $ranked->window()->partitionBy($staff->team)->orderBy($staff->salary, desc: true);
        $rank = $byTeam->rowNumber();
        $top = new SelectQuery(['name' => $staff->name], (new Rows())->from($ranked)->where($rank->equals(1))->orderBy($staff->name));
        self::assertSame([['name' => 'Boss'], ['name' => 'Ops']], $this->db()->fetchAll($top));

        $staff = self::staff();
        $query = (new Rows())->from($staff);
        $w = $query->window()->partitionBy($staff->team)->orderBy($staff->id);
        $query = new SelectQuery([
            'id' => $staff->id,
            'running' => $w->sum($staff->salary),
            'previous' => $w->lag($staff->salary, 1, 0),
            'last' => $w->rows(null, null)->lastValue($staff->name),
            'rank' => $query->window()->orderBy($staff->salary, desc: true)->denseRank(),
        ], $query->orderBy($staff->id));

        self::assertSame([
            ['id' => 1, 'running' => '50', 'previous' => 0, 'last' => 'Jr', 'rank' => 1],
            ['id' => 2, 'running' => '80', 'previous' => 50, 'last' => 'Jr', 'rank' => 2],
            ['id' => 3, 'running' => '90', 'previous' => 30, 'last' => 'Jr', 'rank' => 4],
            ['id' => 4, 'running' => '30', 'previous' => 0, 'last' => 'QA', 'rank' => 2],
            ['id' => 5, 'running' => '50', 'previous' => 30, 'last' => 'QA', 'rank' => 3],
        ], $this->db()->fetchAll($query));
    }

    #[TestDox('Upsert: insert or update by the name key, with a condition; do nothing; UPDATE reads the old row')]
    public function testUpsert(): void
    {
        $staff = self::staff();
        // id is generated, so the name is the only key a new row can break: MySQL may name it too
        $hire = static fn (string $name, int $salary): InsertQuery => (new Rows())->insert($staff, ['name' => $name, 'team' => 'c', 'salary' => $salary]);
        $raise = $hire('Dev', 35);
        $this->db()->execute($raise->onConflictUpdate(
            ['name'],
            ['salary' => $raise->excluded($staff->salary), 'team' => $staff->team->concat('+')],
            $staff->salary->less($raise->excluded($staff->salary)),
        ));
        $lower = $hire('Ops', 1);
        $this->db()->execute($lower->onConflictUpdate(['name'], ['salary' => $lower->excluded($staff->salary)], $staff->salary->less($lower->excluded($staff->salary))));
        $this->db()->execute($hire('New', 5)->onConflictUpdate(['name'], ['salary' => 0]));
        $this->db()->execute($hire('QA', 99)->onConflictDoNothing(['name']));
        $this->db()->execute($hire('Jr', 99)->onConflictDoNothing());

        $staff = self::staff();
        // salary is written first, yet boss_id gets the old salary (MySQL: the assignments are reordered)
        $this->db()->execute((new Rows())->from($staff)->where($staff->id->in(1, 2))->update($staff, ['salary' => $staff->id, 'boss_id' => $staff->salary]));

        $staff = self::staff();
        self::assertSame([
            ['name' => 'Boss', 'team' => 'a', 'salary' => 1, 'boss_id' => 50],
            ['name' => 'Dev', 'team' => 'a+', 'salary' => 2, 'boss_id' => 35],
            ['name' => 'Jr', 'team' => 'a', 'salary' => 10, 'boss_id' => 2],
            ['name' => 'New', 'team' => 'c', 'salary' => 5, 'boss_id' => null],
            ['name' => 'Ops', 'team' => 'b', 'salary' => 30, 'boss_id' => 1],
            ['name' => 'QA', 'team' => 'b', 'salary' => 20, 'boss_id' => 4],
        ], $this->db()->fetchAll(new SelectQuery([
            'name' => $staff->name, 'team' => $staff->team, 'salary' => $staff->salary, 'boss_id' => $staff->boss_id,
        ], (new Rows())->from($staff)->orderBy($staff->name))));
    }

    #[TestDox('The key of an upsert: the row is found by it and by no other, in MySQL too, whatever is described; by an expression')]
    public function testConflictKey(): void
    {
        $t = new Table('q_keys', columns: [
            'id' => Column::integer()->identity()->primaryKey(),
            'mail' => Column::varchar(50)->nullable(),
            'phone' => Column::varchar(20)->nullable()->unique(),
            'n' => Column::integer()->notNull()->default(0),
        ], indexes: ['mail' => Index::on(static fn (Table $t) => $t->getString('mail')->lower())->unique()]);
        $db = $this->db();
        $bare = new Table('q_keys');
        $rows = static fn (): array => array_map(array_values(...), $db->fetchAll(Sql::select('SELECT mail, phone, n FROM q_keys ORDER BY id')));

        foreach ([$t, $bare] as $of) {
            $db->execute(new DropTable([$t], ifExists: true));
            $db->execute(new CreateTable($t));
            $db->execute(new InsertQuery($t, new Values(['mail' => 'ann', 'phone' => '1'], ['mail' => 'bob', 'phone' => '2'])));
            $mail = $of->getString('mail');
            $add = static fn (?string $mail, string $phone): InsertQuery => (new Rows())->insert($of, ['mail' => $mail, 'phone' => $phone]);

            $db->execute($add('ANN', '3')->onConflictUpdate([$mail->lower()], ['n' => 1]));
            self::assertSame([['ann', '1', 1], ['bob', '2', 0]], $rows());
            $db->execute($add('x', '2')->onConflictUpdate(['phone'], ['mail' => 'bill', 'n' => $of->getInteger('n')->plus(5)]));
            self::assertSame([['ann', '1', 1], ['bill', '2', 5]], $rows());
            $db->execute($add('BILL', '9')->onConflictDoNothing([$mail->lower()]));
            $db->execute($add('new', '3')->onConflictUpdate([$of->getString('phone')], ['n' => 7]));
            self::assertSame([['ann', '1', 1], ['bill', '2', 5], ['new', '3', 0]], $rows());

            // another person's phone: neither changed nor passed over in silence
            foreach ([
                $add('other', '1')->onConflictUpdate([$mail->lower()], ['n' => 100]),
                $add('other', '1')->onConflictDoNothing([$mail->lower()]),
                $add(null, '1')->onConflictUpdate([$mail->lower()], ['n' => 100], $of->getInteger('n')->less(0)),
                (new Rows())->from(new Values(['p' => '1']))->insert($of, ['phone' => '1'])->onConflictUpdate([$mail->lower()], ['n' => 100]),
            ] as $i => $query) {
                try {
                    $db->execute($query);
                    self::fail("Nothing said of the phone: $i.");
                } catch (QueryException) {
                    self::assertSame([['ann', '1', 1], ['bill', '2', 5], ['new', '3', 0]], $rows());
                }
            }

            // rows of a query, a text of another collation
            $from = new Values(['m' => 'ANN'], ['m' => 'zed']);
            $db->execute((new Rows())->from($from)->insert($of, ['mail' => $from->getString('m')])->onConflictUpdate([$mail->lower()], ['n' => 50]));
            $db->execute(Sql::insert("INSERT INTO q_keys (mail, n) SELECT v.m, 1 FROM (VALUES ('Zed')) AS v (m) ON CONFLICT (LOWER(mail)) DO UPDATE SET n = excluded.n + 1"));
            self::assertSame([['ann', '1', 50], ['bill', '2', 5], ['new', '3', 0], ['zed', null, 2]], $rows());
        }
    }

    #[TestDox('A unique index of some rows: its condition is said, among; MySQL has no such index')]
    public function testConflictAmong(): void
    {
        $t = new Table('q_live', columns: [
            'mail' => Column::varchar(50)->notNull(),
            'gone' => Column::integer()->nullable(),
            'n' => Column::integer()->notNull()->default(0),
        ], indexes: $this->db()->family() === 'mysql' ? [] : ['live' => Index::on('mail')->unique()->where(static fn (Table $t) => $t->getInteger('gone')->same(null)->or($t->getInteger('gone')->equals(5)))]);
        $live = $t->gone->same(null)->or($t->gone->equals(5));
        $insert = (new Rows())->insert($t, ['mail' => 'a']);

        if ($this->db()->family() === 'mysql') {
            $this->expectException(PlacementException::class);
            $this->db()->execute($insert->onConflictUpdate(['mail'], ['n' => 1], among: $live));
        }

        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $this->db()->execute(new InsertQuery($t, new Values(['mail' => 'a', 'gone' => 1], ['mail' => 'a', 'gone' => null])));
        $this->db()->execute($insert->onConflictUpdate(['mail'], ['n' => 1], among: $live));
        $this->db()->execute($insert->onConflictDoNothing(['mail'], among: $live));
        $this->db()->execute(Sql::insert("INSERT INTO {$t} (mail) VALUES ('a') ON CONFLICT (mail) WHERE gone IS NOT DISTINCT FROM NULL OR gone = 5 DO UPDATE SET n = {$t}.n + 1"));
        self::assertSame([[null, 2], [1, 0]], array_map(array_values(...), $this->db()->fetchAll(Sql::select("SELECT gone, n FROM {$t} ORDER BY n DESC"))));
    }

    #[TestDox('Several rows from Values: INSERT … VALUES (…), (…), with an upsert; the same from the string syntax')]
    public function testInsertValues(): void
    {
        $staff = self::staff();
        $rows = new \EugeneErg\Preparer\Source\Values(
            ['name' => 'A', 'team' => 'c', 'salary' => 1],
            ['name' => 'Dev', 'team' => 'c', 'salary' => 99], // a key that is there: updated
            ['name' => 'B', 'team' => 'c', 'salary' => 2],
        );
        $insert = new InsertQuery($staff, $rows);
        $insert = $insert->onConflictUpdate(['name'], ['salary' => $insert->excluded($staff->salary)]);
        self::assertStringContainsString('VALUES (', $this->db()->compile($insert)->sql);
        $this->db()->execute($insert);

        $data = new \EugeneErg\Preparer\Source\Values(['who' => 'C', 'pay' => 3], ['who' => 'D', 'pay' => 4]);
        $this->db()->execute((new Rows())->from($data)->insert($staff, ['name' => $data->getString('who'), 'salary' => $data->getNumeric('pay'), 'team' => 'd']));
        $this->db()->execute(\EugeneErg\Preparer\Sql::insert("INSERT INTO q_staff (name, team, salary) VALUES ('E', 'e', 5), ('F', 'e', 6)"));

        $staff = self::staff();
        self::assertSame(
            [['name' => 'A', 'salary' => 1], ['name' => 'B', 'salary' => 2], ['name' => 'C', 'salary' => 3], ['name' => 'D', 'salary' => 4],
                ['name' => 'Dev', 'salary' => 99], ['name' => 'E', 'salary' => 5], ['name' => 'F', 'salary' => 6]],
            $this->db()->fetchAll(new SelectQuery(['name' => $staff->name, 'salary' => $staff->salary], (new Rows())->from($staff)->where($staff->name->in('A', 'B', 'C', 'D', 'Dev', 'E', 'F'))->orderBy($staff->name))),
        );
    }

    #[TestDox('FULL JOIN, native or made of two readings; NULLs after an outer join go where they are asked')]
    public function testFullJoin(): void
    {
        $rows = fn (SelectQuery $query): array => array_map(static fn (array $row): array => array_values($row), $this->db()->fetchAll($query));
        $staff = self::staff();
        $other = self::staff();

        self::assertSame(
            [['Boss', 'Dev'], ['Boss', 'Ops'], ['Dev', 'Jr'], ['Jr', null], ['Ops', 'QA'], ['QA', null], [null, 'Boss']],
            $rows(Sql::select("SELECT a.name, b.name AS other FROM $staff a FULL JOIN $other b ON b.boss_id = a.id ORDER BY a.name, b.name")),
        );
        // the primary key is never NULL, but its row may be missing
        self::assertSame([[null, 1], [1, 2], [1, 4]], $rows(Sql::select("SELECT a.id, b.id AS other FROM $staff a FULL JOIN $other b ON b.boss_id = a.id ORDER BY a.id NULLS FIRST, b.id FETCH FIRST 3 ROWS ONLY")));
        self::assertSame([['Boss', 2], ['QA', null]], $rows(Sql::select("SELECT a.name, b.id FROM $staff a LEFT JOIN $other b ON b.boss_id = a.id WHERE a.name IN ('Boss', 'QA') AND (b.id IS NULL OR b.id = 2) ORDER BY b.id")));
        // grouped, joined further, and inside a condition
        self::assertSame([['a', 4], ['b', 2], [null, 1]], $rows(Sql::select("SELECT a.team, COUNT(*) AS n FROM $staff a FULL JOIN $other b ON b.boss_id = a.id GROUP BY a.team ORDER BY a.team")));
        self::assertSame(
            [['Boss', null, null], ['Dev', 'Boss', null], ['Jr', 'Dev', 'Boss']],
            $rows(Sql::select("SELECT b.name, a.name AS boss, c.name AS top FROM $staff a FULL JOIN $other b ON b.boss_id = a.id LEFT JOIN q_staff c ON c.id = a.boss_id WHERE b.team = 'a' ORDER BY b.id")),
        );
        self::assertSame([[1]], $rows(Sql::select("SELECT s.id FROM q_staff s WHERE EXISTS (FROM q_staff a FULL JOIN q_staff b ON b.boss_id = a.id WHERE a.id IS NULL AND b.id = s.id)")));
        // two of them: one is on the left of the other
        self::assertSame([[8]], $rows(Sql::select("SELECT COUNT(*) AS n FROM q_staff a FULL JOIN q_staff b ON b.boss_id = a.id FULL JOIN q_staff c ON c.id = b.id AND c.name <> 'Jr'")));
        self::assertSame([[1], [2], [3], [4], [5], [null]], $rows(Sql::select("SELECT s.id FROM $staff s GROUP BY ROLLUP (s.id) ORDER BY s.id")));
    }

    #[TestDox('FULL JOIN: an enum and a set come out of it as they were')]
    public function testFullJoinTypes(): void
    {
        $table = static fn (string $name): Table => new Table($name, columns: [
            'id' => Column::integer()->primaryKey(),
            'size' => Column::enum(['small', 'big', 'huge']),
            'tags' => Column::set(['x', 'y', 'z']),
        ]);
        [$a, $b] = [$table('q_full_a'), $table('q_full_b')];

        foreach ([$a, $b] as $t) {
            $this->db()->execute(new DropTable([$t], ifExists: true));
            $this->db()->execute(new CreateTable($t));
        }

        foreach ([[$a, 1, 'huge'], [$a, 2, 'big'], [$b, 2, 'huge'], [$b, 3, 'big'], [$b, 4, 'small']] as [$t, $id, $size]) {
            $this->db()->execute((new Rows())->insert($t, ['id' => $id, 'size' => $size, 'tags' => ['x', 'z']]));
        }

        self::assertSame([
            ['id' => null, 'left' => null, 'right' => 'small', 'tags' => ['x', 'z']],
            ['id' => null, 'left' => null, 'right' => 'big', 'tags' => ['x', 'z']],
            ['id' => 2, 'left' => 'big', 'right' => 'huge', 'tags' => ['x', 'z']],
            ['id' => 1, 'left' => 'huge', 'right' => null, 'tags' => null],
        ], $this->db()->fetchAll(new SelectQuery(['id' => $a->id, 'left' => $a->size, 'right' => $b->size, 'tags' => $b->tags], (new Rows())->from($a)->from($b, $b->id->equals($a->id), JoinType::Full)->orderBy($b->size))));

        foreach ([$a, $b] as $t) {
            $this->db()->execute(new DropTable([$t]));
        }
    }

    private function db(): Connection
    {
        return $this->db ?? throw new \LogicException('No connection.');
    }
}
