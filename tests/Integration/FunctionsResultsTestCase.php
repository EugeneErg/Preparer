<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Enum\JsonStep;
use EugeneErg\Preparer\Source\Unnest;
use InvalidArgumentException;
use EugeneErg\Preparer\Enum\DatePart;
use EugeneErg\Preparer\Type\NumericType;
use EugeneErg\Preparer\Syntax\SyntaxException;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\JsonType;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Source\Series;
use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Tests\Connection;
use EugeneErg\Preparer\Value\Intervals;
use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Expression\Function\NewUuid;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Enum\JsonShape;
use EugeneErg\Preparer\Enum\JsonWrapper;
use EugeneErg\Preparer\Enum\Nulls;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Enum\TimeUnit;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Type\IntervalType;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Functions and aggregates give the same answers in both databases (docs/functions.md): each value is
 * checked against what it must be, so a dialect that renders a function its own way is caught.
 */
abstract class FunctionsResultsTestCase extends TestCase
{
    private ?Connection $db = null;

    private ?PDO $pdo = null;

    abstract protected static function connect(): ?PDO;

    abstract protected static function prepare(PDO $pdo): void;

    protected function setUp(): void
    {
        $pdo = static::connect();

        if ($pdo === null) {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        static::prepare($pdo);
        $this->db = new Connection($pdo);
        $this->pdo = $pdo;
        $t = self::table();
        $this->db->execute(new DropTable([$t], ifExists: true));
        $this->db->execute(new CreateTable($t));
        $pdo->exec("INSERT INTO f_rows (id, n, s, d, b, g) VALUES
            (1, 2.5, '  Hello World ', '2026-01-31 13:45:10', true, 'a'),
            (2, -2.5, 'abcabc', '2026-03-04 00:00:00', false, 'a'),
            (3, NULL, NULL, NULL, NULL, 'b')");
    }

    /**
     * @return Table<array{id: Column<\EugeneErg\Preparer\Type\NumericType>, n: Column<\EugeneErg\Preparer\Type\NumericType>,
     *     s: Column<\EugeneErg\Preparer\Type\StringType>, d: Column<\EugeneErg\Preparer\Type\DateTimeType>,
     *     b: Column<\EugeneErg\Preparer\Type\BooleanType>, g: Column<\EugeneErg\Preparer\Type\StringType>}>
     */
    private static function table(): Table
    {
        return new Table('f_rows', columns: [
            'id' => Column::integer()->primaryKey(),
            'n' => Column::decimal(10, 2)->nullable(),
            's' => Column::varchar(50)->nullable(),
            'd' => Column::timestamp()->nullable(),
            'b' => Column::boolean()->nullable(),
            'g' => Column::varchar(5),
        ]);
    }

    #[TestDox('A series of dates: forward and back, by days, hours and months, the same as in PHP; a day the month lacks fails')]
    public function testSeries(): void
    {
        $from = new DateTimeImmutable('2026-01-10');

        foreach (['P1D', 'P3D', 'PT7H', 'P1M', 'P2M'] as $text) {
            foreach ([false, true] as $back) {
                foreach ([-70, -31, -1, 0, 5, 31, 59, 90] as $days) {
                    $step = new DateInterval($text);
                    $step->invert = $back ? 1 : 0;
                    $to = $from->modify("$days days");
                    $expected = [];

                    for ($date = $from; $back ? $date >= $to : $date <= $to; $date = $date->add($step)) {
                        $expected[] = $date->format('Y-m-d H:i:s');
                    }

                    $date = Series::dates($from, $to, $step);
                    $rows = $this->rows(new SelectQuery(['d' => $date->value()], (new Rows())->from($date)->orderBy($date->value(), desc: $back)));
                    self::assertSame($expected, array_map(static fn (array $row): string => is_string($row['d']) ? substr($row['d'], 0, 19) : '', $rows), "$text $days");
                }
            }
        }

        $this->expectExceptionMessage('no such date: 2026-01-31');
        $month = Series::dates(new DateTimeImmutable('2026-01-31'), new DateTimeImmutable('2026-03-31'), new DateInterval('P1M'));
        $this->rows(new SelectQuery(['d' => $month->value()], (new Rows())->from($month)));
    }

    #[TestDox('Parts of a date are those of PHP: weeks of ISO at the turn of a year, seconds from 1970')]
    public function testDateParts(): void
    {
        $t = new Table('f_parts', columns: ['id' => Column::integer()->notNull(), 'at' => Column::timestamp()->nullable(), 'tz' => Column::timestampTz()->nullable(), 'd' => Column::date()->nullable()]);
        $db = $this->db ?? self::fail();
        $db->execute(new DropTable([$t], ifExists: true));
        $db->execute(new CreateTable($t));
        $days = ['2026-12-31 23:59:59.999999', '2027-01-01 00:00:00.000001', '2027-01-04 10:20:30', '2024-12-30 01:02:03.5', '2024-02-29 12:00:00', '2023-01-01 00:00:00', '2028-12-31 05:06:07', '1970-01-01 00:00:01', '1969-12-31 23:59:58.5'];

        foreach ($days as $i => $day) {
            $at = new DateTimeImmutable($day . '+02:00');
            // MySQL's TIMESTAMP begins with 1970
            $db->execute((new Rows())->insert($t, ['id' => $i, 'at' => $at, 'tz' => $at->getTimestamp() > 0 ? $at : null, 'd' => $at]));
        }

        $parts = [];

        foreach (['QUARTER', 'WEEK', 'ISOYEAR', 'DOY', 'MICROSECOND', 'EPOCH'] as $part) {
            $parts[$part] = $t->at->extract(DatePart::from($part));
        }

        $rows = $db->fetchAll((new Rows())->from($t)->orderBy($t->id)->select([...$parts, 'moment' => $t->tz->extract(DatePart::Epoch), 'day' => $t->d->extract(DatePart::Epoch), 'dw' => $t->d->extract(DatePart::Week)]));

        foreach ($days as $i => $day) {
            $utc = new DateTimeImmutable($day . '+00:00');
            $moment = (new DateTimeImmutable($day . '+02:00'))->getTimestamp();
            self::assertSame([
                'QUARTER' => intdiv((int) $utc->format('n') + 2, 3), 'WEEK' => (int) $utc->format('W'), 'ISOYEAR' => (int) $utc->format('o'), 'DOY' => (int) $utc->format('z') + 1,
                'MICROSECOND' => (int) $utc->format('u'), 'EPOCH' => $utc->getTimestamp(), 'moment' => $moment > 0 ? $moment : null, 'day' => $utc->setTime(0, 0)->getTimestamp(), 'dw' => (int) $utc->format('W'),
            ], array_map(static fn (mixed $v): ?int => is_numeric($v) ? (int) $v : null, $rows[$i]), $day);
        }

        $now = $db->fetchOne(Sql::select("SELECT EXTRACT(EPOCH FROM CURRENT_TIMESTAMP) AS e, EXTRACT(WEEK FROM DATE '2027-01-01') AS w, EXTRACT(QUARTER FROM TIMESTAMP '2026-05-05 00:00:00') AS q"));
        self::assertEqualsWithDelta(time(), $now['e'] ?? 0, 5);
        self::assertSame([53, 2], [$now['w'] ?? null, $now['q'] ?? null]);

        // the day of a time is not rounded up, of a column too
        $db->execute((new Rows())->from($t)->where($t->id->equals(0))->update($t, ['d' => $t->at]));
        self::assertSame('2026-12-31 00:00:00', $db->fetchOne(Sql::select("SELECT CAST(d AS text) AS d FROM {$t} WHERE id = 0"))['d'] ?? null);
        $db->execute(new DropTable([$t]));
    }

    #[TestDox('Bits: 64 of them, the first is the sign, the same in both; BIT_AND, BIT_OR, BIT_XOR are NULL over no rows')]
    public function testBits(): void
    {
        $db = $this->db ?? throw new \LogicException('No database.');
        $t = new Table('f_bits', columns: [
            'id' => Column::integer()->primaryKey(),
            'a' => Column::integer()->nullable(),
            'n' => Column::integer(),
            'g' => Column::integer(),
            'eight' => Column::bits(8),
        ]);
        $db->execute(new DropTable([$t], ifExists: true));
        $db->execute(new CreateTable($t));

        foreach ([[1, 13, 2, 1, 5], [2, -13, 1, 1, 200], [3, 2147483647, 31, 2, 0], [4, null, 0, 3, 1]] as [$id, $a, $n, $g, $eight]) {
            $db->execute((new Rows())->insert($t, ['id' => $id, 'a' => $a, 'n' => $n, 'g' => $g, 'eight' => $eight]));
        }

        foreach ([
            'a & 5' => [5, 1, 5, null],
            'a | 5' => [13, -9, 2147483647, null],
            'a # n' => [15, -14, 2147483616, null],
            '~a' => [-14, 12, -2147483648, null],
            '~~a' => [13, -13, 2147483647, null],
            '~(n + 1)' => [-4, -3, -33, -2],
            '(~n) + 1' => [-2, -1, -31, 0],
            'a << 3' => [104, -104, 17179869176, null],
            'a << 40' => [14293651161088, -14293651161088, -1099511627776, null],
            'a << n' => [52, -26, 4611686016279904256, null],
            'a >> 1' => [6, -7, 1073741823, null],
            'a >> n' => [3, -7, 0, null],
            'a >> 63' => [0, -1, 0, null],
            'a & n & 7' => [0, 1, 7, null],
            'n + 1 & 3' => [3, 2, 0, 1],
            'a & 1 = 1' => [true, true, true, null],
            'n & 1 IN (1, 5)' => [false, true, true, false],
            'eight & 4' => [4, 0, 0, 0],
            '-8 >> 1' => [-4, -4, -4, -4],
            '5 & 4' => [4, 4, 4, 4],
            '1 << 63' => array_fill(0, 4, PHP_INT_MIN),
        ] as $sql => $expected) {
            // @phpstan-ignore preparer.rawInterpolation (the texts are listed above)
            self::assertSame($expected, array_column($db->fetchAll(Sql::select("SELECT {$sql} AS x FROM {$t} ORDER BY id")), 'x'), $sql);
        }

        $q = (new Rows())->from($t);
        self::assertSame(
            [['id' => 1, 'x' => -31]],
            $db->fetchAll(new SelectQuery(['id' => $t->id, 'x' => $t->a->bitXor($t->n)->bitOr(1)->shiftLeft(2)->shiftRight(1)->bitNot()], $q->where($t->a->bitAnd(12)->equals(12))->where($t->n->less(3))->orderBy($t->id))),
        );
        self::assertSame([['x' => 5]], $db->fetchAll(Sql::select("SELECT a & :mask AS x FROM {$t} WHERE id = 1"), ['mask' => 7]));

        $q = (new Rows())->from($t)->groupBy($t->g)->orderBy($t->g);
        $rows = [
            ['g' => 1, 'every' => 1, 'some' => -1, 'odd' => -2, 'positive' => 13],
            ['g' => 2, 'every' => 2147483647, 'some' => 2147483647, 'odd' => 2147483647, 'positive' => 2147483647],
            ['g' => 3, 'every' => null, 'some' => null, 'odd' => null, 'positive' => null],
        ];
        self::assertSame($rows, $db->fetchAll(new SelectQuery(['g' => $t->g, 'every' => $q->bitAnd($t->a), 'some' => $q->bitOr($t->a), 'odd' => $q->bitXor($t->a), 'positive' => $q->bitOr($t->a, $t->a->greater(0))], $q)));
        self::assertSame($rows, $db->fetchAll(Sql::select("SELECT g, BIT_AND(a) AS \"every\", BIT_OR(a) AS \"some\", BIT_XOR(a) AS odd, BIT_OR(a) FILTER (WHERE a > 0) AS positive FROM {$t} GROUP BY g ORDER BY g")));

        $this->expectExceptionMessage('a shift is from 0 to 63 bits, not 91');
        $db->fetchAll(Sql::select("SELECT a << (n + 60) AS x FROM {$t}"));
    }

    #[TestDox('Bits in a CHECK and a computed column are read back as they were')]
    public function testBitsOfTable(): void
    {
        $db = $this->db ?? throw new \LogicException('No database.');
        $t = new Table('f_bits', columns: [
            'a' => Column::integer(),
            'both' => Column::bigInt()->generated(static fn (Table $t) => $t->getInteger('a')->bitAnd(6)),
            'odd' => Column::bigInt()->generated(static fn (Table $t) => $t->getInteger('a')->bitXor(3)->bitNot()),
            'more' => Column::bigInt()->generated(static fn (Table $t) => $t->getInteger('a')->shiftLeft(3)->bitOr(1)),
        ]);
        $t->check($t->a->bitAnd(1)->equals(1), 'f_bits_odd');
        $db->execute(new DropTable([$t], ifExists: true));
        $db->execute(new CreateTable($t));
        $db->execute((new Rows())->insert($t, ['a' => 7]));
        self::assertSame([['a' => 7, 'both' => 6, 'odd' => -5, 'more' => 57]], $db->fetchAll(Sql::select("SELECT a, both, odd, more FROM {$t}")));

        $read = $db->schema()->table('f_bits') ?? throw new \LogicException('No table.');
        self::assertSame($db->compile(new CreateTable($t))->sql, $db->compile(new CreateTable($read))->sql);
    }

    #[TestDox('1.5e3 is 1500: a decimal of all its digits')]
    public function testExponent(): void
    {
        $db = $this->db ?? self::fail();

        foreach ([
            '1e5' => '100000', '1.5E+3' => '1500', '1.5e-3' => '0.0015', '0e0' => '0', '12.345e1' => '123.45', '12345678901234567.25e2' => '1234567890123456725', '-2e0' => '-2',
            '1e30' => '1' . str_repeat('0', 30), '1e-10' => '0.0000000001', '7e0 / 2' => '3.5', '1.25e1' => '12.5',
            '.5' => '0.5', '5.' => '5', '-.25' => '-0.25', '.5e1' => '5', '5.e1' => '50', '5. / 2' => '2.5', '1+.5' => '1.5',
        ] as $sql => $expected) {
            $x = $db->fetchValue(Sql::statement("SELECT CAST($sql AS numeric(50, 12)) AS x")); // @phpstan-ignore preparer.rawInterpolation (the test passes strings through)
            self::assertIsScalar($x);
            self::assertSame($expected, rtrim(rtrim((string) $x, '0'), '.') === '' ? '0' : rtrim(str_contains((string) $x, '.') ? rtrim((string) $x, '0') : (string) $x, '.'), $sql);
        }
    }

    #[TestDox('Numbers: ROUND halves away from zero, MOD keeps the sign, a cast to integer rounds')]
    public function testNumbers(): void
    {
        $t = self::table();
        $q = new SelectQuery([
            'round' => $t->n->round(), 'round1' => $t->n->round(1), 'abs' => $t->n->abs(), 'floor' => $t->n->floor(),
            'ceil' => $t->n->ceil(), 'mod' => $t->id->mod(2), 'pow' => $t->id->power(2), 'sign' => $t->n->sign(),
            'int' => $t->n->toInteger(), 'text' => $t->id->toString()->padLeft(3, '0'),
        ], (new Rows())->from($t)->where($t->id->less(3))->orderBy($t->id));

        self::assertSame([
            ['round' => 3.0, 'round1' => 2.5, 'abs' => 2.5, 'floor' => 2.0, 'ceil' => 3.0, 'mod' => 1.0, 'pow' => 1.0, 'sign' => 1.0, 'int' => 3.0, 'text' => '001'],
            ['round' => -3.0, 'round1' => -2.5, 'abs' => 2.5, 'floor' => -3.0, 'ceil' => -2.0, 'mod' => 0.0, 'pow' => 4.0, 'sign' => -1.0, 'int' => -3.0, 'text' => '002'],
        ], $this->rows($q));
    }

    #[TestDox('Texts cut and filled on one side; a condition that is false for sure; the place of a row among all, as a part of one')]
    public function testSides(): void
    {
        $text = Sql::value('  ab ');
        $day = $this->rows(new SelectQuery(['day' => Sql::currentDate()]))[0]['day'];

        self::assertIsString($day);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d 00:00:00$/', $day);
        self::assertSame([['left' => 'ab ', 'right' => '  ab', 'filled' => 'ab---', 'no' => true, 'unknown' => false]], $this->rows(new SelectQuery([
            'left' => $text->trimLeft(), 'right' => $text->trimRight(), 'filled' => $text->trim()->padRight(5, '-'),
            'no' => Sql::value(1)->greater(2)->isFalse(), 'unknown' => Sql::value(1)->equals(Sql::value(null))->isFalse(),
        ])));

        $values = new Values(['id' => 1, 'x' => 10], ['id' => 2, 'x' => 10], ['id' => 3, 'x' => 20], ['id' => 4, 'x' => 30], ['id' => 5, 'x' => 40]);
        $q = (new Rows())->from($values)->orderBy($values->getInteger('id'));
        $w = $q->window()->orderBy($values->getInteger('x'));
        self::assertSame([[0.0, 0.4], [0.0, 0.4], [0.5, 0.6], [0.75, 0.8], [1.0, 1.0]], array_map(
            static fn (array $row): array => array_values($row),
            $this->rows(new SelectQuery(['percent' => $w->percentRank(), 'part' => $w->cumeDist()], $q)),
        ));
    }

    #[TestDox('Rounding to a side, to digits after the point and before it; a double as the decimal it is written as')]
    public function testCuts(): void
    {
        $x = Sql::value(-2.567);
        $n = Sql::value(1234);
        $double = $n->minus(1228.71)->sqrt(); // 2.3
        self::assertSame([['floor' => -2.57, 'ceil' => -2.56, 'cut' => -2.56, 'whole' => -2.0, 'hundreds' => 1200.0, 'up' => 1300.0, 'dropped' => 1200.0, 'double' => 2.3, 'half' => 3.0]], $this->rows(new SelectQuery([
            'floor' => $x->floor(2), 'ceil' => $x->ceil(2), 'cut' => $x->truncate(2), 'whole' => $x->truncate(),
            'hundreds' => $n->floor(-2), 'up' => $n->ceil(-2), 'dropped' => $n->truncate(-2),
            'double' => $double->floor(1), 'half' => $n->minus(1227.75)->sqrt()->round(),
        ])));
        self::assertSame([['a' => 2.56, 'b' => 2.57, 'c' => 2.56, 'd' => 1200.0, 'e' => 2.0]], $this->rows(Sql::select('SELECT FLOOR(2.567, 2) AS a, CEIL(2.567, 2) AS b, TRUNC(2.567, 2) AS c, FLOOR(1234, -2) AS d, TRUNC(2.5) AS e')));
    }

    #[TestDox('Division: digits enough to round them, by zero fails; of whole numbers beside a fraction nothing is cut')]
    public function testDivision(): void
    {
        $rows = static fn (string $list): string => $list . " FROM (SELECT 2 AS a, 3 AS b UNION ALL SELECT 6, 3) x ORDER BY x.a";

        foreach ([
            'ROUND(x.a / x.b, 6)' => ['0.666667', '2.000000'], 'ROUND(2 / 3, 10)' => ['0.6666666667', '0.6666666667'], 'x.b * 2 / x.a' => ['3', '1'],
            '(x.a + 1) / 4' => ['0.75', '1.75'], 'x.a / NULLIF(x.b - 3, 0)' => [null, null], 'ROUND(AVG(x.a + x.b) OVER () / 7, 8)' => ['1.00000000', '1.00000000'],
            'CASE WHEN x.a = 6 THEN 1 ELSE x.a / 4 END' => ['0.5', '1'], 'COALESCE(NULLIF(x.a, 2), 0.5)' => ['0.5', '6'], 'GREATEST(x.a, 2.5)' => ['2.5', '6'],
            'CASE WHEN x.b = 3 THEN 5 ELSE 1 / (x.b - 3) END' => ['5', '5'],
        ] as $string => $expected) {
            $of = $this->rows(Sql::select('SELECT ' . $rows($string . ' AS s'))); // @phpstan-ignore preparer.sqlNotLiteral (the strings are here)
            self::assertEquals(array_map(static fn (?string $x): ?float => $x === null ? null : (float) $x, $expected), array_column($of, 's'), $string);
        }

        self::assertEquals([['s' => 0.333333]], $this->rows(Sql::select('SELECT ROUND(AVG(x.a), 6) AS s FROM (SELECT 0 AS a UNION ALL SELECT 0 UNION ALL SELECT 1) x')));

        foreach (['x.a / (x.b - 3)', 'x.a / 0', 'mod(x.a, x.b - 3)', '1 / 0'] as $string) {
            try {
                $this->rows(Sql::select('SELECT ' . $rows($string . ' AS s'))); // @phpstan-ignore preparer.sqlNotLiteral (the strings are here)
                self::fail($string);
            } catch (QueryException $e) {
                self::assertStringContainsString('division by zero', $e->getMessage());
            }
        }
    }

    #[TestDox('Logarithms, powers, roots, angles; what they have no answer for fails in both')]
    public function testMathematics(): void
    {
        $of = static fn (int|float $x): NumericType => Sql::value($x);

        foreach ([
            [$of(1)->ln(), 'LN(1)', 0], [$of(1)->exp(), 'EXP(1)', M_E], [$of(1000)->log(10), 'LOG(10, 1000)', 3], [$of(81)->log(3), 'LOG(3, 81)', 4],
            [$of(125)->root(3), 'ROOT(125, 3)', 5], [$of(-32)->root(5), 'ROOT(-32, 5)', -2], [$of(9)->root(2), 'ROOT(9, 2)', 3], [$of(2)->root(4), 'ROOT(2, 4)', 2 ** 0.25],
            [$of(30)->degrees()->sin(), 'SIN(RADIANS(30))', 0.5], [$of(M_PI)->radians()->cos(), 'COS(3.141592653589793)', -1], [$of(45)->degrees()->tan(), 'TAN(RADIANS(45))', 1],
            [$of(1)->asin()->toDegrees(), 'DEGREES(ASIN(1))', 90], [$of(-1)->acos()->toRadians(), 'ACOS(-1)', M_PI], [$of(1)->atan()->toDegrees(), 'DEGREES(ATAN(1))', 45],
            [$of(1)->atan2(-1)->toDegrees(), 'DEGREES(ATAN2(1, -1))', 135], [$of(180)->degrees()->toDegrees(), '180', 180],
        ] as [$object, $string, $expected]) {
            $row = $this->rows(Sql::select("SELECT $string AS s")); // @phpstan-ignore preparer.rawInterpolation (the strings are here)
            self::assertEqualsWithDelta($expected, $row[0]['s'], 1e-12, $string);
            self::assertSame($row, $this->rows(new SelectQuery(['s' => $object])), $string);
        }

        foreach (['LN(0)', 'LOG(10, -1)', 'LOG(1, 5)', 'SQRT(-1)', 'ROOT(-16, 4)', 'ASIN(2)', 'ACOS(-1.5)', 'EXP(1000)'] as $string) {
            try {
                $this->rows(Sql::select("SELECT $string AS s")); // @phpstan-ignore preparer.rawInterpolation (the strings are here)
                self::fail($string);
            } catch (QueryException) {
            }

            self::assertNull($this->rows(Sql::select('SELECT LN(NULL) AS s'))[0]['s']);
        }

        foreach (['write LOG(10, x) or LN(x)' => 'LOG(5)', 'LOG(10, x)' => 'LOG10(5)', 'ROOT(x, 3)' => 'CBRT(8)', 'TRUNC(x, 2)' => 'TRUNCATE(5, 1)', 'from 2' => 'ROOT(8, 1)', 'whole number written in place' => 'FLOOR(5, 1.5)', 'up to 30' => 'CEIL(5, 31)'] as $message => $string) {
            try {
                Sql::select("SELECT $string AS s"); // @phpstan-ignore preparer.rawInterpolation (the strings are here)
                self::fail($string);
            } catch (SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    #[TestDox('Strings: SUBSTRING, TRIM, REPLACE, POSITION, LEFT, REVERSE; ILIKE ignores case in both')]
    public function testStrings(): void
    {
        $t = self::table();
        $q = new SelectQuery([
            'sub' => $t->s->substring(3, 4), 'trim' => $t->s->trim(), 'rep' => $t->s->replace('b', 'X'),
            'pos' => $t->s->position('c'), 'left' => $t->s->left(3), 'rev' => $t->s->reverse(), 'il' => $t->s->ilike('%WORLD%'),
            'nullif' => $t->g->nullIf('a'),
        ], (new Rows())->from($t)->orderBy($t->id));

        self::assertSame([
            ['sub' => 'Hell', 'trim' => 'Hello World', 'rep' => '  Hello World ', 'pos' => 0.0, 'left' => '  H', 'rev' => ' dlroW olleH  ', 'il' => true, 'nullif' => null],
            ['sub' => 'cabc', 'trim' => 'abcabc', 'rep' => 'aXcaXc', 'pos' => 3.0, 'left' => 'abc', 'rev' => 'cbacba', 'il' => false, 'nullif' => null],
            ['sub' => null, 'trim' => null, 'rep' => null, 'pos' => null, 'left' => null, 'rev' => null, 'il' => null, 'nullif' => 'b'],
        ], $this->rows($q));
    }

    #[TestDox('MD5 and SHA2 of a text are those of PHP, whatever is in it; of bytes too; an index is made of them')]
    public function testHashes(): void
    {
        self::assertNotNull($this->db);
        $t = new Table('h_rows', columns: ['id' => Column::integer()->primaryKey(), 's' => Column::text()->nullable(), 'b' => Column::binary()->nullable()]);
        $this->db->execute(new DropTable([$t], ifExists: true));
        $this->db->execute(new CreateTable($t));
        $texts = [1 => 'Привет \\ \\x41 é', 2 => '', 3 => null];

        foreach ($texts as $id => $text) {
            $this->db->execute(Sql::insert('INSERT INTO h_rows (id, s, b) VALUES (:id, :s, :b)'), ['id' => $id, 's' => $text, 'b' => $id === 1 ? 'abc' : null]);
        }

        $q = (new Rows())->from($t)->orderBy($t->id);
        $q = new SelectQuery(['md5' => $t->s->md5(), 'sha224' => $t->s->sha2(224), 'sha256' => $t->s->sha2(), 'sha384' => $t->s->sha2(384), 'sha512' => $t->s->sha2(512)], $q);
        $of = static fn (string $algo): array => array_map(static fn (?string $text): ?string => $text === null ? null : hash($algo, $text), array_values($texts));
        $rows = $this->db->fetchAll($q);

        foreach (['md5', 'sha224', 'sha256', 'sha384', 'sha512'] as $algo) {
            self::assertSame($of($algo), array_column($rows, $algo), $algo);
        }

        self::assertSame(
            ['m' => md5('abc'), 's' => hash('sha256', 'abc')],
            $this->db->fetchOne(new SelectQuery(['m' => $t->b->md5(), 's' => $t->b->sha2()], (new Rows())->from($t)->where($t->id->equals(1)))),
        );
        self::assertSame(hash('sha512', 'a'), $this->db->fetchValue(Sql::select("SELECT SHA2('a', 512) AS x")));

        $this->db->execute(new CreateIndex('h_rows_hash', $t, [$t->s->sha2()], unique: true));
        self::assertSame(2, $this->db->fetchValue(Sql::select("SELECT id FROM {$t} WHERE SHA2(s, 256) = SHA2('', 256)")));

        if ($this->db->family() === 'postgres') {
            $this->expectExceptionMessage('E15');
        }

        self::assertSame(sha1('a'), $this->db->fetchValue(Sql::select("SELECT SHA1('a') AS x")));
    }

    #[TestDox('Uuids: new for each row and each call, of versions 4 and 7, as a value, as a default and as that default read back')]
    public function testUuids(): void
    {
        self::assertNotNull($this->db);
        $t = new Table('u_rows', columns: [
            'id' => Column::uuid()->primaryKey()->default(Sql::uuidV7()),
            'token' => Column::uuid()->default(Sql::randomUuid()),
            'n' => Column::integer(),
        ]);
        $this->db->execute(new DropTable([$t], ifExists: true));
        $this->db->execute(new CreateTable($t));
        $before = (int) floor(microtime(true) * 1000);

        $this->db->execute(Sql::statement("INSERT INTO {$t} (n) VALUES (1), (2)"));
        usleep(2000);
        $this->db->execute(Sql::statement("INSERT INTO {$t} (id, token, n) SELECT UUIDV7(), GEN_RANDOM_UUID(), n + 2 FROM {$t}"));
        $rows = $this->db->fetchAll(Sql::select("SELECT id, token, n FROM {$t} ORDER BY id"));

        self::assertCount(4, $rows);
        self::assertCount(8, array_unique([...array_column($rows, 'id'), ...array_column($rows, 'token')]));
        self::assertGreaterThan(2, $rows[2]['n'], 'later ones are greater');
        self::assertGreaterThan(2, $rows[3]['n'], 'later ones are greater');

        foreach ($rows as $row) {
            self::assertIsString($row['id']);
            self::assertIsString($row['token']);
            self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $row['id']);
            self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $row['token']);
            self::assertEqualsWithDelta($before, hexdec(substr(str_replace('-', '', $row['id']), 0, 12)), 60000);
        }

        $two = $this->db->fetchOne(new SelectQuery(['a' => Sql::randomUuid(), 'b' => Sql::randomUuid()]));
        self::assertNotNull($two);
        self::assertNotSame($two['a'], $two['b']);

        $read = $this->db->schema()->table('u_rows')?->getColumns();
        self::assertNotNull($read);
        self::assertEquals(new NewUuid(true), $read['id']->default);
        self::assertEquals(new NewUuid(false), $read['token']->default);
    }

    #[TestDox('GREATEST / LEAST skip NULLs in both; booleans turn into true / false')]
    public function testGreatestAndCasts(): void
    {
        $t = self::table();
        $q = new SelectQuery([
            'greatest' => Sql::greatest($t->n, $t->id), 'least' => Sql::least($t->n, $t->id), 'b' => $t->b->toString(),
        ], (new Rows())->from($t)->orderBy($t->id));

        self::assertSame([
            ['greatest' => 2.5, 'least' => 1.0, 'b' => 'true'],
            ['greatest' => 2.0, 'least' => -2.5, 'b' => 'false'],
            ['greatest' => 3.0, 'least' => 3.0, 'b' => null],
        ], $this->rows($q));
    }

    #[TestDox('A date of PHP into a column with a time zone is the same moment whatever the session\'s zone; into one without — its time on its own clock')]
    public function testMoments(): void
    {
        $t = new Table('f_moments', columns: [
            'id' => Column::integer()->primaryKey(),
            'm' => Column::timestampTz()->nullable(),
            'w' => Column::timestamp()->nullable(),
        ]);
        $db = $this->db ?? throw new \LogicException('No connection.');
        $db->execute(new DropTable([$t], ifExists: true));
        $db->execute(new CreateTable($t));
        $pdo = $this->pdo ?? throw new \LogicException('No connection.');
        // PostgreSQL reads '+03:00' as POSIX does, west of Greenwich: its zones by name
        $zone = static fn (bool $moscow) => $pdo->exec($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
            ? "SET TIME ZONE '" . ($moscow ? 'Europe/Moscow' : 'UTC') . "'"
            : "SET time_zone = '" . ($moscow ? '+03:00' : '+00:00') . "'");
        $midnight = new DateTimeImmutable('2026-01-02 00:00:00+00:00');

        $zone(true);
        $db->execute(new InsertQuery($t, new Values(['id' => 1, 'm' => $midnight, 'w' => $midnight])));
        $zone(false);

        $three = new DateTimeImmutable('2026-01-02 03:00:00+03:00');
        $row = $db->fetchAll(new SelectQuery([
            'm' => $t->m, 'w' => $t->w, 'equal' => $t->m->equals($three), 'later' => $t->m->greater($three->modify('-1 second')),
            'between' => $t->m->between($three->modify('-1 hour'), $three), 'clock' => $t->w->equals(new DateTimeImmutable('2026-01-02 00:00:00+05:00')),
        ], (new Rows())->from($t)))[0] ?? [];
        $utc = static fn (mixed $v): string => $v instanceof DateTimeImmutable ? $v->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s') : 'not a date';

        self::assertSame(
            ['2026-01-02 00:00:00', '2026-01-02 00:00:00', true, true, true, true],
            [$utc($row['m'] ?? null), $utc($row['w'] ?? null), $row['equal'] ?? null, $row['later'] ?? null, $row['between'] ?? null, $row['clock'] ?? null],
        );
    }

    #[TestDox('Dates: truncation (weeks from Monday), months added to the 31st, whole-unit differences, ISO day of week')]
    public function testDates(): void
    {
        $t = self::table();
        $from = new DateTimeImmutable('2026-01-01 23:00:00');
        $q = new SelectQuery([
            'month' => $t->d->truncate(TimeUnit::Month), 'week' => $t->d->truncate(TimeUnit::Week),
            'quarter' => $t->d->truncate(TimeUnit::Quarter), 'plus' => $t->d->plus(2, TimeUnit::Month),
            'minus' => $t->d->minus(2, TimeUnit::Day), 'dow' => $t->d->dayOfWeek(),
            'days' => $t->d->diff($from, TimeUnit::Day), 'calendarDays' => $t->d->calendarDiff($from, TimeUnit::Day), 'hours' => $t->d->diff($from, TimeUnit::Hour), 'text' => $t->d->toString(),
        ], (new Rows())->from($t)->where($t->id->less(3))->orderBy($t->id));

        self::assertSame([
            ['month' => '2026-01-01 00:00:00', 'week' => '2026-01-26 00:00:00', 'quarter' => '2026-01-01 00:00:00', 'plus' => '2026-03-31 13:45:10',
                'minus' => '2026-01-29 13:45:10', 'dow' => 6.0, 'days' => 29.0, 'calendarDays' => 30.0, 'hours' => 710.0, 'text' => '2026-01-31 13:45:10'],
            ['month' => '2026-03-01 00:00:00', 'week' => '2026-03-02 00:00:00', 'quarter' => '2026-01-01 00:00:00', 'plus' => '2026-05-04 00:00:00',
                'minus' => '2026-03-02 00:00:00', 'dow' => 3.0, 'days' => 61.0, 'calendarDays' => 62.0, 'hours' => 1465.0, 'text' => '2026-03-04 00:00:00'],
        ], $this->rows($q));
    }

    #[TestDox('Aggregates: STRING_AGG in order, BOOL_AND / BOOL_OR, FILTER; over no rows NULL (COUNT 0)')]
    public function testAggregates(): void
    {
        $t = self::table();
        $q = (new Rows())->from($t);
        $q = new SelectQuery([
            'g' => $t->g, 'agg' => $q->stringAgg($t->s, '|', [[$t->id, true]]), 'all' => $q->boolAnd($t->b), 'any' => $q->boolOr($t->b),
            'pos' => $q->count(filter: $t->n->greater(0)), 'neg' => $q->sum($t->n, filter: $t->n->less(0)),
        ], $q->groupBy($t->g)->orderBy($t->g));

        self::assertSame([
            ['g' => 'a', 'agg' => 'abcabc|  Hello World ', 'all' => false, 'any' => true, 'pos' => 1.0, 'neg' => -2.5],
            ['g' => 'b', 'agg' => null, 'all' => null, 'any' => null, 'pos' => 0.0, 'neg' => null],
        ], $this->rows($q));

        $string = Sql::select("SELECT g, LISTAGG(s, '|') WITHIN GROUP (ORDER BY id DESC) AS agg, EVERY(b) AS all_, SOME(b) AS any_,
            count(*) FILTER (WHERE n > 0) AS pos, sum(n) FILTER (WHERE n < 0) AS neg FROM f_rows GROUP BY g ORDER BY g");
        self::assertSame(array_map('array_values', $this->rows($q)), array_map('array_values', $this->rows($string)));
    }

    #[TestDox('GROUP BY ROLLUP: subtotal rows, told apart by grouping()')]
    public function testRollup(): void
    {
        $t = self::table();
        $q = (new Rows())->from($t);
        $q = new SelectQuery(['g' => $t->g, 'total' => $q->grouping($t->g), 'n' => $q->count()], $q->groupByRollup($t->g)->orderBy($q->grouping($t->g))->orderBy($t->g));

        self::assertSame([
            ['g' => 'a', 'total' => 0.0, 'n' => 2.0],
            ['g' => 'b', 'total' => 0.0, 'n' => 1.0],
            ['g' => null, 'total' => 1.0, 'n' => 3.0],
        ], $this->rows($q));
    }

    #[TestDox('Whole months passed: the most months that keep the day and do not pass the date (docs/intervals.md) — January 31 → March 30 is 0')]
    public function testMonths(): void
    {
        $cases = [
            ['2026-02-28 00:00:00', '2026-01-31 00:00:00', 0, 0, 1],
            ['2026-03-03 00:00:00', '2026-01-31 00:00:00', 0, 0, 2],
            ['2026-03-30 00:00:00', '2026-01-31 00:00:00', 0, 0, 2],
            ['2026-03-31 00:00:00', '2026-01-31 00:00:00', 2, 0, 2],
            ['2026-04-15 00:00:00', '2026-01-31 00:00:00', 2, 0, 3],
            ['2026-02-28 10:00:00', '2026-01-28 12:00:00', 0, 0, 1],
            ['2025-02-28 00:00:00', '2024-02-29 00:00:00', 11, 0, 12],
            ['2025-03-01 00:00:00', '2024-02-29 00:00:00', 11, 0, 13], // February 29, 2025 does not exist
            ['2026-01-31 00:00:00', '2026-03-31 00:00:00', -2, 0, -2],
            ['2026-01-31 00:00:00', '2026-02-28 00:00:00', 0, 0, -1],
            ['2026-02-01 00:00:00', '2026-01-31 23:59:00', 0, 0, 1],
        ];

        foreach ($cases as [$a, $b, $months, $years, $calendar]) {
            $value = Sql::value(new DateTimeImmutable($a));
            $other = new DateTimeImmutable($b);
            $q = new SelectQuery([
                'months' => $value->diff($other, TimeUnit::Month),
                'years' => $value->diff($other, TimeUnit::Year),
                'calendar' => $value->calendarDiff($other, TimeUnit::Month),
            ]);
            self::assertSame([['months' => (float) $months, 'years' => (float) $years, 'calendar' => (float) $calendar]], $this->rows($q), "$a − $b");
        }
    }

    #[TestDox('every() / some(): never unknown — a NULL fails every() and is no match for some(); an empty query is every()')]
    public function testEverySome(): void
    {
        $t = self::table();
        // each query reads its own f_rows: one source object is in one place of a statement
        $rows = static function (string $g): array {
            $x = self::table();

            return [(new Rows())->from($x)->where($x->g->equals($g)), $x];
        };
        [$b, $xb] = $rows('b');
        [$a, $xa] = $rows('a');
        [$z, $xz] = $rows('z');
        [$a2, $xa2] = $rows('a');
        $q = new SelectQuery([
            'id' => $t->id,
            'below_b' => $b->every($t->id->less($xb->id)),
            'below_a_n' => $a->every($t->n->less($xa->n)), // NULLs on either side: unknown, so not every
            'none' => $z->every($t->id->less($xz->id)),
            'any_a' => $a2->some($t->id->equals($xa2->id)),
            'same_n' => $t->n->same(null),
        ], (new Rows())->from($t)->orderBy($t->id));

        self::assertSame([
            ['id' => 1.0, 'below_b' => true, 'below_a_n' => false, 'none' => true, 'any_a' => true, 'same_n' => false],
            ['id' => 2.0, 'below_b' => true, 'below_a_n' => false, 'none' => true, 'any_a' => true, 'same_n' => false],
            ['id' => 3.0, 'below_b' => false, 'below_a_n' => false, 'none' => true, 'any_a' => false, 'same_n' => true],
        ], $this->rows($q));

        $rows = $this->rows(Sql::select("SELECT id FROM f_rows WHERE (FROM f_rows AS x WHERE x.g = 'b').every(id < x.id)
            AND (FROM f_rows AS y WHERE y.s ILIKE '%C%').some(id = y.id) ORDER BY id"));
        self::assertSame([['id' => 2.0]], $rows);
    }

    #[TestDox('CUBE and GROUPING SETS: the same rows in MySQL, read once per set')]
    public function testCube(): void
    {
        $t = self::table();
        $q = (new Rows())->from($t);
        $q = new SelectQuery(['g' => $t->g, 'b' => $t->b, 'n' => $q->count(), 'total_g' => $q->grouping($t->g)], $q->groupByCube($t->g, $t->b)->orderBy($q->grouping($t->g))->orderBy($q->grouping($t->b))->orderBy($q->count(), true));
        $rows = $this->rows($q);
        self::assertCount(9, $rows); // 3 pairs, 2 by g, 3 by b (true, false, NULL), the total
        self::assertSame(['g' => null, 'b' => null, 'n' => 3.0, 'total_g' => 1.0], $rows[8]);

        $sets = (new Rows())->from($t);
        $sets = new SelectQuery(['g' => $t->g, 'n' => $sets->count()], $sets->groupingSets([$t->g], [])->orderBy($sets->grouping($t->g))->orderBy($t->g));
        self::assertSame([['g' => 'a', 'n' => 2.0], ['g' => 'b', 'n' => 1.0], ['g' => null, 'n' => 3.0]], $this->rows($sets));
    }

    #[TestDox('Regular expressions: case by the flag, every match replaced with $1, the whole first match')]
    public function testRegex(): void
    {
        $s = Sql::value('Order-12, order-345 and ORDER-6');
        $q = new SelectQuery([
            'm' => $s->matches('order-\\d+'), 'case' => $s->matches('^order'), 'nocase' => $s->matches('^order', true),
            'r' => $s->replaceMatches('order-(\\d+)', '#$1'), 'all' => $s->replaceMatches('order-\\d+', '[$0]', true),
            'f' => $s->firstMatch('o(r)der-\\d+'), 'none' => $s->firstMatch('xyz'),
        ]);

        self::assertSame([[
            'm' => true, 'case' => false, 'nocase' => true, 'r' => 'Order-12, #345 and ORDER-6',
            'all' => '[Order-12], [order-345] and [ORDER-6]', 'f' => 'order-345', 'none' => null,
        ]], $this->rows($q));
    }

    #[TestDox('INTERVAL and date functions in the string syntax')]
    public function testDateStringSyntax(): void
    {
        $rows = $this->rows(Sql::select("SELECT d + INTERVAL '2' MONTH AS plus, d - INTERVAL '2' DAY AS minus, date_trunc('week', d) AS week,
            extract(isodow from d) AS dow, date_diff('hour', CAST('2026-01-01 23:00:00' AS timestamp), d) AS hours FROM f_rows WHERE id = 1"));
        self::assertSame([['plus' => '2026-03-31 13:45:10', 'minus' => '2026-01-29 13:45:10', 'week' => '2026-01-26 00:00:00', 'dow' => 6.0, 'hours' => 710.0]], $rows);
    }

    #[TestDox('NULLs in an order: greater than any value unless said (last ascending, first descending), NULLS FIRST / LAST — the same in both')]
    public function testNullsOrder(): void
    {
        $t = self::table();
        $ids = fn (SelectQuery $q): array => array_column($this->rows($q), 'id');
        $order = static fn (bool $desc, ?Nulls $nulls): SelectQuery => new SelectQuery(['id' => $t->id], (new Rows())->from($t)->orderBy($t->n, $desc, $nulls));

        self::assertSame([2.0, 1.0, 3.0], $ids($order(false, null)));
        self::assertSame([3.0, 1.0, 2.0], $ids($order(true, null)));
        self::assertSame([3.0, 2.0, 1.0], $ids($order(false, Nulls::First)));
        self::assertSame([1.0, 2.0, 3.0], $ids($order(true, Nulls::Last)));
        self::assertSame([3.0, 2.0, 1.0], $ids(Sql::select('SELECT id FROM f_rows ORDER BY n NULLS FIRST')));
        self::assertSame([2.0, 1.0, 3.0], $ids(Sql::select('SELECT id FROM f_rows ORDER BY n ASC')));

        $q = (new Rows())->from($t);
        $rank = $q->window()->orderBy($t->n, true)->rowNumber();
        self::assertSame([3.0, 1.0, 2.0], $ids(new SelectQuery(['id' => $t->id], $q->orderBy($rank))));
    }

    #[TestDox('Intervals of the standard: months and durations stored, read back as DateInterval, compared, added, multiplied; the schema keeps them')]
    public function testIntervals(): void
    {
        self::assertNotNull($this->db);
        $t = new Table('i_rows', columns: [
            'id' => Column::integer()->primaryKey(),
            'term' => Column::months()->nullable(),
            'pause' => Column::duration()->nullable(),
            'at' => Column::timestamp(),
        ]);
        $this->db->execute(new DropTable([$t], ifExists: true));
        $this->db->execute(new CreateTable($t));
        $this->db->execute((new InsertQuery($t, new Values(
            ['id' => 1, 'term' => new DateInterval('P1Y2M'), 'pause' => new DateInterval('P1DT2H3M4S'), 'at' => new DateTimeImmutable('2026-01-31 10:00:00')],
            ['id' => 2, 'term' => Sql::months(-3), 'pause' => Sql::seconds(0.5), 'at' => new DateTimeImmutable('2026-03-15 00:00:00')],
        ))));

        $rows = $this->db->fetchAll(new SelectQuery(['term' => $t->term, 'pause' => $t->pause], (new Rows())->from($t)->orderBy($t->id)));
        self::assertSame(['+P1Y2M0DT0H0M0S', '+P0Y0M1DT2H3M4S', '-P0Y3M0DT0H0M0S', '+P0Y0M0DT0H0M0S.500000'], [
            self::interval($rows[0]['term'] ?? null), self::interval($rows[0]['pause'] ?? null),
            self::interval($rows[1]['term'] ?? null), self::interval($rows[1]['pause'] ?? null),
        ]);

        $q = new SelectQuery([
            'twice' => $t->term->times(2), 'half' => $t->pause->divide(2), 'sum' => $t->pause->plus(new DateInterval('PT1H')),
            'months' => $t->term->toMonths(), 'seconds' => $t->pause->toSeconds(), 'fits' => $t->pause->divide(new DateInterval('PT1H')),
            'longer' => $t->pause->greater(new DateInterval('P1D')), 'later' => $t->at->plus($t->pause),
            'back' => $t->at->plus($t->pause)->minus($t->pause), 'since' => $t->at->plus($t->pause)->since($t->at)->equals($t->pause),
            'march' => $t->at->plus(2, TimeUnit::Month), 'year' => $t->at->plus(new DateInterval('P1Y')),
        ], (new Rows())->from($t)->where($t->id->equals(1)));
        $row = $this->db->fetchAll($q)[0] ?? [];
        self::assertSame(['+P2Y4M0DT0H0M0S', '+P0Y0M0DT13H1M32S', '+P0Y0M1DT3H3M4S'], [self::interval($row['twice']), self::interval($row['half']), self::interval($row['sum'])]);
        self::assertSame([14, 93784.0, 26.051, true, true], [(int) $row['months'], (float) $row['seconds'], round((float) $row['fits'], 3), $row['longer'], $row['since']]);
        self::assertSame(['2026-02-01 12:03:04', '2026-01-31 10:00:00', '2026-03-31 10:00:00', '2027-01-31 10:00:00'], array_map(
            static fn (mixed $d): string => $d instanceof DateTimeInterface ? $d->format('Y-m-d H:i:s') : '?',
            [$row['later'], $row['back'], $row['march'], $row['year']],
        ));

        $string = $this->db->fetchAll(Sql::select("SELECT {$t}.term * 2 AS twice, {$t}.at + INTERVAL '1-2' YEAR TO MONTH AS later,
            {$t}.at + {$t}.pause - {$t}.at AS pause, {$t}.pause / INTERVAL '1' HOUR AS fits, {$t}.at - INTERVAL '0 02:03:04.5' DAY TO SECOND AS earlier
            FROM {$t} WHERE {$t}.pause > INTERVAL '1' DAY AND {$t}.term <= INTERVAL '2' YEAR"))[0] ?? [];
        self::assertSame(['+P2Y4M0DT0H0M0S', '2027-03-31 10:00:00', '+P0Y0M1DT2H3M4S', 26.051, '2026-01-31 07:56:55'], [
            self::interval($string['twice']), $string['later'] instanceof DateTimeInterface ? $string['later']->format('Y-m-d H:i:s') : '?',
            self::interval($string['pause']), round((float) $string['fits'], 3),
            $string['earlier'] instanceof DateTimeInterface ? $string['earlier']->format('Y-m-d H:i:s') : '?',
        ]);

        $read = $this->db->schema()->table('i_rows');
        self::assertNotNull($read);
        self::assertSame([TypeKind::Months, TypeKind::Duration], [$read->getColumns()['term']->type->kind ?? null, $read->getColumns()['pause']->type->kind ?? null]);
    }

    #[TestDox('Intervals: a day the month lacks fails (January 31 + 1 month), so taking the months away always gives the date back; ½ month fails')]
    public function testIntervalsThatFail(): void
    {
        self::assertNotNull($this->db);
        $t = self::table();

        foreach ([
            'no such date: 2026-01-31 + 1 month' => new SelectQuery(['x' => $t->d->plus(Sql::months(1))], (new Rows())->from($t)->where($t->id->equals(1))),
            'not a whole number of months' => new SelectQuery(['x' => Sql::months(3)->times($t->n)], (new Rows())->from($t)->where($t->id->equals(1))),
        ] as $reason => $q) {
            try {
                $this->db->fetchAll($q);
                self::fail('No error: ' . $reason);
            } catch (\EugeneErg\Preparer\Exception\QueryException $e) {
                self::assertStringContainsString($reason, $e->getMessage());
            }
        }
    }

    #[TestDox('Mixed intervals (docs/intervals.md): stored, read back as DateInterval, added by parts, multiplied; months first going forward and time first going back, so it can be taken back; compared after any date, NULL when it depends on it')]
    public function testMixedIntervals(): void
    {
        self::assertNotNull($this->db);
        $t = new Table('mx_rows', columns: [
            'id' => Column::integer()->primaryKey(),
            'span' => Column::interval()->nullable(),
            'at' => Column::timestamp(),
            'to' => Column::timestamp(),
        ]);
        $this->db->execute(new DropTable([$t], ifExists: true));
        $this->db->execute(new CreateTable($t));
        $this->db->execute(new InsertQuery($t, new Values(
            ['id' => 1, 'span' => new DateInterval('P1M2DT3H'), 'at' => new DateTimeImmutable('2026-01-28 23:00:00'), 'to' => new DateTimeImmutable('2026-03-30 00:00:00')],
            ['id' => 2, 'span' => Sql::months(2)->plus(Sql::seconds(-86400.5)), 'at' => new DateTimeImmutable('2026-01-31 00:00:00'), 'to' => new DateTimeImmutable('2026-03-30 00:00:00')],
        )));
        $at = static fn (mixed $d): string => $d instanceof DateTimeInterface ? $d->format('Y-m-d H:i:s.u') : '?';

        $rows = $this->db->fetchAll(new SelectQuery([
            'span' => $t->span, 'later' => $t->at->plus($t->span), 'back' => $t->at->plus($t->span)->minus($t->span),
            'negated' => $t->at->plus($t->span)->plus($t->span->negate()), 'period' => $t->to->intervalSince($t->at),
            'again' => $t->at->plus($t->to->intervalSince($t->at)), 'before' => $t->at->intervalSince($t->to), 'again before' => $t->to->plus($t->at->intervalSince($t->to)),
            'thrice' => $t->span->times(3), 'months' => $t->span->months(), 'time' => $t->span->time(),
            'over 27 days' => $t->span->greater(new DateInterval('P27D')), 'over 31 days' => $t->span->greater(new DateInterval('P31D')),
            'under 70 days' => $t->span->less(new DateInterval('P70D')), 'same' => $t->span->equals(new DateInterval('P1M2DT3H')),
        ], (new Rows())->from($t)->orderBy($t->id)));
        self::assertSame(['+P0Y1M2DT3H0M0S', '2026-03-03 02:00:00.000000', '2026-01-28 23:00:00.000000', '2026-01-28 23:00:00.000000', '+P0Y2M1DT1H0M0S',
            '2026-03-30 00:00:00.000000', '-P0Y2M1DT1H0M0S', '2026-01-28 23:00:00.000000', '+P0Y3M6DT9H0M0S', '+P0Y1M0DT0H0M0S', '+P0Y0M2DT3H0M0S', true, null, true, true], [
            self::interval($rows[0]['span']), $at($rows[0]['later']), $at($rows[0]['back']), $at($rows[0]['negated']), self::interval($rows[0]['period']),
            $at($rows[0]['again']), self::interval($rows[0]['before']), $at($rows[0]['again before']), self::interval($rows[0]['thrice']),
            self::interval($rows[0]['months']), self::interval($rows[0]['time']), $rows[0]['over 27 days'], $rows[0]['over 31 days'], $rows[0]['under 70 days'], $rows[0]['same'],
        ]);
        // 2 months − 1 day 0.5 s after January 31: the time first, then the months — March 29, 23:59:59.5; January 31 → March 30 is 58 days
        self::assertSame(['2026-03-29 23:59:59.500000', '2026-01-31 00:00:00.000000', '+P0Y0M58DT0H0M0S', '2026-03-30 00:00:00.000000'], [
            $at($rows[1]['later']), $at($rows[1]['back']), self::interval($rows[1]['period']), $at($rows[1]['again']),
        ]);

        $string = $this->db->fetchAll(Sql::select("SELECT INTERVAL '1' MONTH + INTERVAL '2' DAY AS total, INTERVAL '1' MONTH > INTERVAL '30' DAY AS depends,
            INTERVAL '1' MONTH < INTERVAL '32' DAY AS shorter, (INTERVAL '1' MONTH + INTERVAL '2' DAY) * 2 = INTERVAL '4' DAY + INTERVAL '2' MONTH AS twice,
            date_interval({$t}.at, {$t}.to) AS period, {$t}.at + date_interval({$t}.at, {$t}.to) AS again FROM {$t} WHERE {$t}.id = 2"))[0] ?? [];
        self::assertSame(['+P0Y1M2DT0H0M0S', null, true, true, '+P0Y0M58DT0H0M0S', '2026-03-30 00:00:00.000000'], [
            self::interval($string['total']), $string['depends'], $string['shorter'], $string['twice'], self::interval($string['period']), $at($string['again']),
        ]);

        $read = $this->db->schema()->table('mx_rows');
        self::assertNotNull($read);
        self::assertSame(TypeKind::Interval, $read->getColumns()['span']->type->kind ?? null);
    }

    #[TestDox('Mixed intervals against a reference in PHP of the rules of docs/intervals.md: sums, whole months between dates, comparisons')]
    public function testMixedIntervalsAgainstReference(): void
    {
        self::assertNotNull($this->db);
        mt_srand(11);
        $failures = [];

        for ($case = 0; $case < 24; ++$case) {
            $from = self::randomDate();
            $to = self::randomDate();
            $months = mt_rand(-30, 30);
            $micro = mt_rand(0, 3) === 0 ? mt_rand(-40, 40) * 86_400_000_000 : mt_rand(-4 * 86_400_000_000, 4 * 86_400_000_000);
            $other = [mt_rand(-3, 3), mt_rand(-100, 100) * 86_400_000_000 + 1];
            $span = Intervals::mixed(Intervals::code($months, $micro));
            $value = new IntervalType(IntervalType::literal($span));
            $q = new SelectQuery([
                'period' => Sql::value($to)->intervalSince($from),
                'less' => $value->less(Intervals::mixed(Intervals::code(...$other))),
                'at most' => $value->lessOrEquals(Intervals::mixed(Intervals::code(...$other))),
            ]);
            $row = $this->db->fetchAll($q)[0] ?? [];
            [$m, $s] = self::referencePeriod($from, $to);
            $want = ['period' => Intervals::of(Intervals::mixed(Intervals::code($m, $s)))[1], 'less' => self::referenceLess($other[0] - $months, $other[1] - $micro, true),
                'at most' => self::referenceLess($other[0] - $months, $other[1] - $micro, false)];
            $got = ['period' => $row['period'] instanceof DateInterval ? Intervals::of($row['period'])[1] : null, 'less' => $row['less'], 'at most' => $row['at most']];

            try {
                $sum = $this->db->fetchAll(new SelectQuery(['x' => Sql::value($from)->plus($span)]))[0]['x'] ?? null;
            } catch (\EugeneErg\Preparer\Exception\QueryException $e) {
                $sum = str_contains($e->getMessage(), 'no such date') ? 'no such date' : $e->getMessage();
            }

            $expected = self::referenceAdd($from, $months, $micro);
            $want['sum'] = $expected?->format('Y-m-d H:i:s.u') ?? 'no such date';
            $got['sum'] = $sum instanceof DateTimeInterface ? $sum->format('Y-m-d H:i:s.u') : $sum;

            if ($got != $want) {
                $failures[] = sprintf('%s → %s, (%d, %d): %s, want %s', $from->format('c'), $to->format('c'), $months, $micro, json_encode($got), json_encode($want));
            }
        }

        self::assertSame([], $failures);
    }

    private static function randomDate(): DateTimeImmutable
    {
        return (new DateTimeImmutable('2024-01-01'))->modify('+' . mt_rand(0, 1500) . ' days')
            ->setTime(mt_rand(0, 23), mt_rand(0, 59), mt_rand(0, 59), mt_rand(0, 1) === 0 ? 0 : mt_rand(0, 999_999));
    }

    /** Months keep the day or there is no such date; time is exact. */
    private static function referenceMonths(DateTimeImmutable $date, int $months): ?DateTimeImmutable
    {
        $index = (int) $date->format('Y') * 12 + (int) $date->format('n') - 1 + $months;
        $first = $date->setDate(intdiv($index, 12), $index % 12 + 1, 1);

        return (int) $date->format('j') > (int) $first->format('t') ? null : $first->setDate((int) $first->format('Y'), (int) $first->format('n'), (int) $date->format('j'));
    }

    private static function referenceAdd(DateTimeImmutable $date, int $months, int $micro): ?DateTimeImmutable
    {
        $time = static fn (DateTimeImmutable $d): DateTimeImmutable => $d->modify(($micro >= 0 ? '+' : '-') . abs($micro) . ' microseconds');

        if ($months >= 0) {
            $moved = self::referenceMonths($date, $months);

            return $moved === null ? null : $time($moved);
        }

        return self::referenceMonths($time($date), $months);
    }

    private static function micro(DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        return ((int) $to->format('U') - (int) $from->format('U')) * 1_000_000 + (int) $to->format('u') - (int) $from->format('u');
    }

    /** @return array{int, int} */
    private static function referencePeriod(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $back = $to < $from;
        [$lo, $hi] = $back ? [$to, $from] : [$from, $to];
        $offset = static fn (DateTimeImmutable $d): int => self::micro($d->setDate((int) $d->format('Y'), (int) $d->format('n'), 1)->setTime(0, 0), $d);
        $months = ((int) $hi->format('Y') * 12 + (int) $hi->format('n')) - ((int) $lo->format('Y') * 12 + (int) $lo->format('n')) - ($offset($hi) < $offset($lo) ? 1 : 0);
        $months -= self::referenceMonths($lo, $months) === null ? 1 : 0;
        $micro = self::micro(self::referenceMonths($lo, $months) ?? $lo, $hi);

        return $back ? [-$months, -$micro] : [$months, $micro];
    }

    /** Is a difference of (months, time) above zero after every date (TRUE), after none (FALSE), or it depends (NULL)? */
    private static function referenceLess(int $months, int $micro, bool $strict): ?bool
    {
        $days = [];

        for ($year = 1600; $year < 2000; ++$year) {
            for ($month = 1; $month <= 12; ++$month) {
                $start = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
                $days[] = intdiv((int) $start->modify('+' . abs($months) . ' months')->format('U') - (int) $start->format('U'), 86400);
            }
        }

        $low = $micro + ($months >= 0 ? min($days) : -max($days)) * 86_400_000_000;
        $high = $micro + ($months >= 0 ? max($days) : -min($days)) * 86_400_000_000;

        return $strict ? ($low > 0 ? true : ($high <= 0 ? false : null)) : ($low >= 0 ? true : ($high < 0 ? false : null));
    }

    private static function interval(mixed $value): string
    {
        return $value instanceof DateInterval ? $value->format('%RP%yY%mM%dDT%hH%iM%sS') . ($value->f > 0 ? sprintf('.%06d', (int) round($value->f * 1_000_000)) : '') : '?';
    }

    #[TestDox('A JSON text written by the query keeps its numbers as written: MySQL would read 1.50 as 1.5 and cut 3.14159… to 16 digits; one MySQL cannot keep fails (E15)')]
    public function testExactJsonNumbers(): void
    {
        $db = $this->db ?? throw new \LogicException('No connection.');
        $t = new \EugeneErg\Preparer\Source\Table('f_exact', columns: ['id' => Column::integer()->primaryKey(), 'j' => Column::json()->nullable()]);
        $db->execute(new DropTable([$t], ifExists: true));
        $db->execute(new CreateTable($t));
        $doc = '{"a": 1.50, "b": 0.1, "c": 3.141592653589793238462643, "d": 12345678901234567890.5, "e": 9223372036854775807, "f": 99999999999999999999, "g": 1e3, "h": [1, -2.50e-2, {"x y": 1.0}], "k": 1, "k": 7.25}';
        $db->execute(new InsertQuery($t, new Values(['id' => 1, 'j' => $doc])));
        $db->execute(Sql::statement("INSERT INTO {$t} (id, j) VALUES (2, CAST('[0.30000000000000004, 2.0]' AS jsonb))"));

        $want = '{"a": 1.50, "b": 0.1, "c": 3.141592653589793238462643, "d": 12345678901234567890.5, "e": 9223372036854775807, "f": 99999999999999999999, "g": 1000, "h": [1, -0.0250, {"x y": 1.0}], "k": 7.25}';
        self::assertSame([['j' => $want, 'c' => '3.141592653589793238462643'], ['j' => '[0.30000000000000004, 2.0]', 'c' => null]], $db->fetchAll(new SelectQuery([
            'j' => $t->j, 'c' => $t->j->get('c')->number(),
        ], (new Rows())->from($t)->orderBy($t->id))));
        self::assertSame([['j' => '{"p": 1.0}']], $db->fetchAll(new SelectQuery(['j' => Sql::json(['p' => 1.0])])));

        if (($this->pdo ?? throw new \LogicException('No connection.'))->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $this->expectException(\EugeneErg\Preparer\Exception\PlacementException::class);
            $db->fetchAll(Sql::select("SELECT CAST('1.5e-40' AS jsonb) AS j"));
        }
    }

    #[TestDox('JSON as PostgreSQL reads it: -> by keys and indexes, jsonb_typeof, ::numeric and ::boolean of a value of that kind')]
    public function testJson(): void
    {
        $t = $this->jsonTable();
        $q = new SelectQuery([
            'kind' => $t->doc->get('user', 'age')->kind(),
            'name' => $t->text->json('user', 'name')->kind(),
            'tag' => $t->doc->get('user', 'tags', 1),
            'none' => $t->doc->get('user', 'tags', 5),
            'index of an object' => $t->doc->get('user', 0),
            'ok' => $t->doc->get('ok')->kind(),
            'same' => $t->text->json()->equals($t->doc),
        ], (new Rows())->from($t)->orderBy($t->id));

        self::assertSame([
            ['kind' => 'number', 'name' => 'string', 'tag' => '"b"', 'none' => null, 'index of an object' => null, 'ok' => 'boolean', 'same' => true],
            ['kind' => 'string', 'name' => 'number', 'tag' => null, 'none' => null, 'index of an object' => null, 'ok' => 'null', 'same' => true],
            ['kind' => 'number', 'name' => null, 'tag' => null, 'none' => null, 'index of an object' => null, 'ok' => null, 'same' => true],
        ], $this->rows($q));

        $adults = new SelectQuery(['id' => $t->id, 'age' => $t->doc->get('user', 'age')->number(), 'ok' => $t->doc->get('ok')->bool()], (new Rows())->from($t)->where($t->id->in(1, 3))
            ->where($t->doc->get('user', 'age')->number()->greater(17))
            ->where($t->text->json('user', 'tags')->equals(['a', 'b'])->or($t->id->equals(3)))
            ->orderBy($t->id));
        self::assertSame([['id' => 1.0, 'age' => 18.0, 'ok' => true], ['id' => 3.0, 'age' => 30.5, 'ok' => null]], $this->rows($adults));

        $object = new SelectQuery(['user' => $t->doc->get('user'), 'php' => Sql::json(['b' => 1.5, 'a' => 'é'])], (new Rows())->from($t)->where($t->id->equals(1)));
        self::assertSame([['user' => '{"age": 18, "name": "Ann", "tags": ["a", "b"]}', 'php' => '{"a": "é", "b": 1.5}']], $this->rows($object));
    }

    #[TestDox('JSON: ::numeric of a value of another kind fails in the database, as in PostgreSQL')]
    public function testJsonOfAnotherKind(): void
    {
        $t = $this->jsonTable();
        $this->expectExceptionMessage('cannot cast jsonb string to type numeric');
        $this->rows(new SelectQuery(['age' => $t->doc->get('user', 'age')->number()], (new Rows())->from($t)->where($t->id->equals(2))));
    }

    #[TestDox('SQL/JSON: JSON_VALUE converts as the standard (a string of digits is a number), a lax path reads members of array elements, JSON_EXISTS, IS JSON')]
    public function testJsonStandard(): void
    {
        $t = $this->jsonTable();
        $q = new SelectQuery([
            'age' => $t->doc->path('user', 'age')->value(SqlType::Integer),
            'name' => $t->text->json()->path('user', 'name')->value(SqlType::String),
            'first tag' => $t->doc->path('user', 'tags', 0)->value(SqlType::String),
            'tag of a scalar' => $t->doc->path('user', 'age', 0)->value(SqlType::Numeric),
            'two tags' => $t->doc->path('user', 'tags')->value(SqlType::String, nullOnError: true),
            'ok' => $t->doc->path('ok')->value(SqlType::Boolean),
            'has tags' => $t->doc->path('user', 'tags')->exists(),
            'is json' => $t->text->isJson(JsonShape::Object),
        ], (new Rows())->from($t)->orderBy($t->id));

        self::assertSame([
            ['age' => 18.0, 'name' => 'Ann', 'first tag' => 'a', 'tag of a scalar' => 18.0, 'two tags' => null, 'ok' => true, 'has tags' => true, 'is json' => true],
            ['age' => 18.0, 'name' => 5.0, 'first tag' => null, 'tag of a scalar' => 18.0, 'two tags' => null, 'ok' => null, 'has tags' => false, 'is json' => true],
            ['age' => 31.0, 'name' => null, 'first tag' => null, 'tag of a scalar' => 30.5, 'two tags' => null, 'ok' => null, 'has tags' => false, 'is json' => true],
        ], $this->rows($q));

        $this->expectExceptionMessage('JSON_VALUE: an array is not a scalar');
        $this->rows(new SelectQuery(['tags' => $t->doc->path('user', 'tags')->value(SqlType::String)], (new Rows())->from($t)->where($t->id->equals(1))));
    }

    #[TestDox('JSON_QUERY: the one item a path finds, or all in an array with a wrapper, the same in both databases')]
    public function testJsonQuery(): void
    {
        $t = $this->jsonTable();
        $q = new SelectQuery([
            'user' => $t->doc->path('user')->query(),
            'tags' => $t->doc->path('user', 'tags')->query(),
            'age' => $t->doc->path('user', 'age')->query(),
            'wrapped' => $t->doc->path('user', 'age')->query(JsonWrapper::Unconditional),
            'kept' => $t->doc->path('user', 'tags')->query(JsonWrapper::Conditional),
            'ok' => $t->doc->path('ok')->query(),
        ], (new Rows())->from($t)->orderBy($t->id));

        // rows() reads text of digits as a number: the JSON 18 is '18'
        self::assertSame([
            ['user' => '{"age": 18, "name": "Ann", "tags": ["a", "b"]}', 'tags' => '["a", "b"]', 'age' => 18.0, 'wrapped' => '[18]', 'kept' => '["a", "b"]', 'ok' => 'true'],
            ['user' => '{"age": "18", "name": 5}', 'tags' => null, 'age' => '"18"', 'wrapped' => '["18"]', 'kept' => null, 'ok' => 'null'],
            ['user' => '{"age": 30.5}', 'tags' => null, 'age' => 30.5, 'wrapped' => '[30.5]', 'kept' => null, 'ok' => null],
        ], $this->rows($q));

        // a lax path through an array finds an item in each element: one item expected without a wrapper
        $two = Sql::json(['list' => [['n' => 1], ['n' => 2]]]);
        self::assertSame([['all' => '[1, 2]', 'none' => null]], $this->rows(new SelectQuery([
            'all' => $two->path('list', 'n')->query(JsonWrapper::Unconditional),
            'none' => $two->path('list', 'n')->query(nullOnError: true),
        ])));
        self::assertSame([['x' => '[1, 2]']], $this->rows(Sql::select("SELECT JSON_QUERY(CAST('{\"a\": [{\"n\": 1}, {\"n\": 2}]}' AS jsonb), '$.a.n' WITH WRAPPER ERROR ON ERROR) AS x")));

        $this->expectExceptionMessage('JSON_QUERY: 2 items, one expected');
        $this->rows(new SelectQuery(['x' => $two->path('list', 'n')->query()]));
    }

    #[TestDox('JSON in the string syntax: -> and casts as in PostgreSQL, JSON_VALUE / JSON_EXISTS / IS JSON of the standard')]
    public function testJsonStringSyntax(): void
    {
        $this->jsonTable();
        $rows = $this->rows(Sql::select("SELECT id, CAST(doc -> 'user' -> 'age' AS numeric) AS age, jsonb_typeof(CAST(text AS jsonb) -> 'ok') AS ok,
            JSON_VALUE(text, '$.user.tags[1]' RETURNING text ERROR ON ERROR) AS tag,
            JSON_VALUE(doc, 'lax $.user.age' RETURNING integer NULL ON ERROR) AS rounded
            FROM j_rows WHERE JSON_EXISTS(doc, '$.user.age') AND text IS JSON OBJECT AND id <> 2 ORDER BY id"));

        self::assertSame([
            ['id' => 1.0, 'age' => 18.0, 'ok' => 'boolean', 'tag' => 'b', 'rounded' => 18.0],
            ['id' => 3.0, 'age' => 30.5, 'ok' => null, 'tag' => null, 'rounded' => 31.0],
        ], $rows);
    }

    #[TestDox('JSON_TABLE: items as rows, columns of every kind, NESTED below and beside, joined, by itself; the errors that are said')]
    public function testJsonTable(): void
    {
        $db = $this->db ?? self::fail();
        $o = new Table('j_table', columns: ['id' => Column::integer(), 'd' => Column::json()->nullable()]);
        $db->execute(new DropTable([$o], ifExists: true));
        $db->execute(new CreateTable($o));
        $items = '{"items":[{"name":"pen","price":"1.5","at":"2026-01-02","tags":["a","b"],"sizes":[1,2]},{"name":"ink","price":7,"tags":[],"sizes":[]},{"name":"nib","sizes":[5]},null]}';

        foreach ([1 => $items, 2 => '{"items":{"name":"one","price":2}}', 3 => null, 4 => '{}'] as $id => $doc) {
            $db->execute((new Rows())->insert($o, ['id' => $id, 'd' => $doc]));
        }

        $rows = static function (string $columns, string $rest, string $list) use ($db, $o): array {
            $sql = "SELECT $list FROM {$o} o JOIN JSON_TABLE(o.d, '$.items[*]' COLUMNS ($columns) ERROR ON ERROR) AS t $rest";

            return array_map(array_values(...), $db->fetchAll(Sql::select($sql))); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
        };
        self::assertSame(
            [[1, 1, 'pen', '1.50'], [1, 2, 'ink', '7.00'], [1, 3, 'nib', null], [1, 4, null, null], [2, 1, 'one', '2.00']],
            $rows("n FOR ORDINALITY, name varchar(20), cost numeric(10, 2) PATH '$.price'", 'ON TRUE ORDER BY o.id, t.n', 'o.id, t.n, t.name, t.cost'),
        );
        self::assertSame(
            [['["a", "b"]', 2, true, 1, 1, '[1, 2]'], ['[]', null, true, 0, null, null], [null, null, false, 0, 5, '[5]'], [null, null, false, 0, null, null]],
            $rows(
                "n FOR ORDINALITY, tags json, at date, has boolean EXISTS PATH '$.tags', two integer EXISTS PATH '$.tags[1]', first smallint PATH '$.sizes[0]', sizes json PATH '$.sizes[*]' WITH WRAPPER",
                'ON o.id = 1 ORDER BY t.n',
                'CAST(t.tags AS text) AS a, EXTRACT(DAY FROM t.at) AS b, t.has, t.two, t.first, CAST(t.sizes AS text) AS c',
            ),
        );
        $tags = "NESTED PATH '$.tags[*]' COLUMNS (i FOR ORDINALITY, tag text PATH '$')";
        self::assertSame(
            [['pen', 1, 'a'], ['pen', 2, 'b'], ['ink', null, null], ['nib', null, null], [null, null, null]],
            $rows("n FOR ORDINALITY, name text, $tags", 'ON o.id = 1 ORDER BY t.n, t.i', 't.name, t.i, t.tag'),
        );
        self::assertSame(
            [['pen', 'a', null], ['pen', 'b', null], ['pen', null, 1], ['pen', null, 2], ['ink', null, null], ['nib', null, 5], [null, null, null]],
            $rows("n FOR ORDINALITY, name text, $tags, NESTED '$.sizes[*]' COLUMNS (k FOR ORDINALITY, size integer PATH '$')", 'ON o.id = 1 ORDER BY t.n, t.i, t.k', 't.name, t.tag, t.size'),
        );
        self::assertSame([[1, 4], [2, 1]], $rows('name text', 'ON TRUE GROUP BY o.id ORDER BY o.id', 'o.id, COUNT(*) AS n'));
        self::assertSame([['id' => 1]], $db->fetchAll(Sql::select("SELECT o.id FROM {$o} o WHERE EXISTS (FROM JSON_TABLE(o.d, '$.items[*]' COLUMNS (price numeric) ERROR ON ERROR) t WHERE t.price > 5)")));
        self::assertSame([['a' => 1], ['a' => 3], ['a' => null]], $db->fetchAll(Sql::select("SELECT x.a FROM JSON_TABLE(CAST('[1,\"x\",3]' AS json), '$[*]' COLUMNS (a integer PATH '$' NULL ON ERROR)) x ORDER BY x.a")));
        self::assertSame(['a' => 1, 'b' => 'q'], $db->fetchOne(Sql::select("SELECT x.a, x.b FROM JSON_TABLE(CAST('{\"a\":1,\"b\":\"q\"}' AS json), '$' COLUMNS (a integer, b text) ERROR ON ERROR) x")));

        // [*] in any path, and in objects
        $sizes = $db->fetchAll((new Rows())->from($o)->orderBy($o->id)->select([
            's' => $o->d->path('items', JsonStep::Each, 'sizes', JsonStep::Each)->query(JsonWrapper::Unconditional),
            'e' => $o->d->path('items', JsonStep::Each, 'price')->exists(),
        ]));
        self::assertSame([['s' => '[1, 2, 5]', 'e' => true], ['s' => null, 'e' => true], ['s' => null, 'e' => null], ['s' => null, 'e' => false]], $sizes);

        foreach ([
            '"a" needs ERROR ON ERROR or NULL ON ERROR' => "JSON_TABLE(CAST('[1]' AS json), '$[*]' COLUMNS (a integer PATH '$')) x",
            'JSON_TABLE is named' => "JSON_TABLE(CAST('[1]' AS json), '$[*]' COLUMNS (a integer PATH '$') ERROR ON ERROR)",
            'Write integer' => "JSON_TABLE(CAST('[1]' AS json), '$[*]' COLUMNS (a int PATH '$') ERROR ON ERROR) x",
            'Two columns of JSON_TABLE are named "A"' => "JSON_TABLE(CAST('[1]' AS json), '$[*]' COLUMNS (a integer, A text) ERROR ON ERROR) x",
            'Only NULL ON EMPTY' => "JSON_TABLE(CAST('[1]' AS json), '$[*]' COLUMNS (a integer DEFAULT 0 ON EMPTY) ERROR ON ERROR) x",
            'is cast after it is read' => "JSON_TABLE(CAST('[1]' AS json), '$[*]' COLUMNS (a date NULL ON ERROR)) x",
            'Part of JSON is a column of json' => "JSON_TABLE(CAST('[1]' AS json), '$[*]' COLUMNS (a text WITH WRAPPER) ERROR ON ERROR) x",
        ] as $message => $source) {
            try {
                Sql::select('SELECT 1 AS a FROM ' . $source);
                self::fail($message);
            } catch (SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        $db->execute(new DropTable([$o]));
    }

    #[TestDox('Two values alike in all but a key or a number are two: in AND, GROUP BY and ORDER BY (MySQL compares only the beginning of a subquery)')]
    public function testAlikeSubqueries(): void
    {
        $db = $this->db ?? self::fail();
        $t = new Table('j_alike', columns: ['i' => Column::integer(), 'd' => Column::json()]);
        $db->execute(new DropTable([$t], ifExists: true));
        $db->execute(new CreateTable($t));

        foreach (['{"a":[1],"b":[],"x":1,"y":2}', '{"a":[1],"b":[2],"x":1,"y":1}', '{"a":[],"b":[1],"x":2,"y":1}', '{"a":[],"b":[],"x":2,"y":2}'] as $i => $doc) {
            $db->execute((new Rows())->insert($t, ['i' => $i + 1, 'd' => $doc]));
        }

        $count = static fn (string $key): NumericType => $t->d->get($key)->asArray(Column::integer())->count();
        $value = static fn (string $key): NumericType => $t->d->path($key)->value(SqlType::Integer)->abs();
        $ids = static fn (Rows $rows): array => array_column($db->fetchAll($rows->select(['i' => $t->i])), 'i');
        $rows = static fn (): Rows => (new Rows())->from($t);

        foreach ([[$count, 1, 0], [$value, 1, 2]] as [$of, $one, $other]) {
            self::assertSame([2], $ids($rows()->where($of($of === $count ? 'a' : 'x')->equals($one)->and($of($of === $count ? 'b' : 'y')->equals($one)))));
            self::assertSame([1], $ids($rows()->where($of($of === $count ? 'a' : 'x')->equals($one)->and($of($of === $count ? 'b' : 'y')->equals($other)))));
        }

        self::assertSame([2, 1, 3, 4], $ids($rows()->orderBy($value('x'))->orderBy($value('y'))));
        $groups = $rows()->groupBy($count('a'))->groupBy($count('b'))->orderBy($count('a'))->orderBy($count('b'));
        self::assertSame(
            [['a' => 0, 'b' => 0, 'n' => 1], ['a' => 0, 'b' => 1, 'n' => 1], ['a' => 1, 'b' => 0, 'n' => 1], ['a' => 1, 'b' => 1, 'n' => 1]],
            $db->fetchAll($groups->select(['a' => $count('a'), 'b' => $count('b'), 'n' => $groups->count()])),
        );
        $db->execute(new DropTable([$t]));
    }

    #[TestDox('JSON || JSON, ->merge(): members of both objects, the second first; else one array; not a text')]
    public function testJsonMerge(): void
    {
        $db = $this->db ?? self::fail();
        $t = new Table('j_merge', columns: ['i' => Column::integer(), 'a' => Column::json()->nullable(), 'b' => Column::json()->nullable()]);
        $db->execute(new DropTable([$t], ifExists: true));
        $db->execute(new CreateTable($t));
        $cases = [
            ['{"a": {"x": 1}, "b": 1}', '{"a": {"y": 2}, "b": null, "c": [1]}', '{"a": {"y": 2}, "b": null, "c": [1]}'],
            ['{"a": 1.50, "*": "s"}', '{"a.b": "d", "q\"q": 1, "я": 2, "": 3}', '{"": 3, "*": "s", "a": 1.50, "a.b": "d", "q\"q": 1, "я": 2}'],
            ['{}', '{}', '{}'],
            ['[1, [2]]', '[[2], 3]', '[1, [2], [2], 3]'],
            ['{"a": 1}', '[2]', '[{"a": 1}, 2]'],
            ['[]', '{}', '[{}]'],
            ['1', '"x"', '[1, "x"]'],
            ['null', '{"a": 1}', '[null, {"a": 1}]'],
            [null, '{}', null],
            ['{}', null, null],
        ];

        foreach ($cases as $i => [$a, $b]) {
            $db->execute((new Rows())->insert($t, ['i' => $i, 'a' => $a, 'b' => $b]));
        }

        $read = static fn (?string $json): mixed => $json === null ? null : json_decode($json, false, flags: JSON_THROW_ON_ERROR);

        foreach ([(new Rows())->from($t)->orderBy($t->i)->select(['x' => $t->a->merge($t->b)]), Sql::select("SELECT t.a || t.b AS x FROM {$t} t ORDER BY t.i")] as $query) {
            foreach (array_column($db->fetchAll($query), 'x') as $i => $x) {
                self::assertEquals($read($cases[$i][2]), $read($x), (string) $i);
            }
        }

        self::assertEquals(
            $read('{"a": {"x": 1}, "b": 2, "c": 3}'),
            $read($db->fetchOne((new Rows())->from($t)->where($t->i->equals(0))->select(['x' => $t->a->merge(['b' => 2])->merge(['c' => 3])]))['x'] ?? null),
        );
        $db->execute(Sql::statement("UPDATE {$t} SET a = a || CAST('{\"z\": 1}' AS json) WHERE i = 2"));
        self::assertEquals($read('{"z": 1}'), $read($db->fetchOne((new Rows())->from($t)->where($t->i->equals(2))->select(['x' => $t->a]))['x'] ?? null));

        try {
            Sql::select("SELECT t.a || 'x' AS x FROM {$t} t");
            self::fail();
        } catch (SyntaxException $e) {
            self::assertStringContainsString('joins two of JSON', $e->getMessage());
        }

        $db->execute(new DropTable([$t]));
    }

    #[TestDox('Members of described JSON by a dot, in every clause; UNNEST of a list with its members as columns; what is unclear is refused')]
    public function testJsonDot(): void
    {
        $db = $this->db ?? self::fail();
        $o = new Table('j_dot', columns: [
            'id' => Column::integer(),
            'raw' => Column::json()->nullable(),
            'data' => Column::json([
                'client' => Column::text(), '*' => Column::text(), 'a.b' => Column::text(), 'value' => Column::integer(), 'id' => Column::integer(),
                'to' => Column::json(['zip' => Column::text(), 'at' => Column::date()]), 'tags' => Column::array(Column::text()),
                'items' => Column::array(Column::json(['name' => Column::text(), 'price' => Column::integer(), 'value' => Column::integer(), 'sizes' => Column::array(Column::integer())])),
            ])->nullable(),
        ]);
        $db->execute(new DropTable([$o], ifExists: true));
        $db->execute(new CreateTable($o));
        $full = '{"client":"Ann","*":"star","a.b":"dot","value":9,"id":77,"to":{"zip":"101","at":"2026-01-02"},"tags":["a","b"],'
            . '"items":[{"name":"pen","price":5,"value":1,"sizes":[1,2]},{"name":"ink","price":7,"value":2,"sizes":[3]}]}';

        foreach ([1 => $full, '{"client":"Bob","items":[]}', '{"client":"Ann","items":[{"name":"pen","price":9}]}', null] as $id => $doc) {
            $db->execute((new Rows())->insert($o, ['id' => $id, 'data' => $doc]));
        }

        $cases = [
            'SELECT o.data.client FROM {o} o ORDER BY o.id' => [['client' => 'Ann'], ['client' => 'Bob'], ['client' => 'Ann'], ['client' => null]],
            "SELECT id FROM {o} WHERE data.client = 'Ann' ORDER BY id" => [['id' => 1], ['id' => 3]],
            'SELECT o.data.to.zip, EXTRACT(DAY FROM o.data.to.at) AS d, (o.data).client FROM {o} o WHERE o.id = 1' => [['zip' => '101', 'd' => 2, 'client' => 'Ann']],
            'SELECT o.data.items[1].price, o.data.items[2].sizes[1] AS s, o.data.tags[2] AS t FROM {o} o WHERE o.id = 1' => [['price' => 5, 's' => 3, 't' => 'b']],
            'SELECT o.data.items[1].price, o.data.items[o.id].name FROM {o} o ORDER BY o.id' => [['price' => 5, 'name' => 'pen'], ['price' => null, 'name' => null], ['price' => 9, 'name' => null], ['price' => null, 'name' => null]],
            'SELECT o.data."*" AS a, o.data."a.b" AS b, o.data.value FROM {o} o WHERE o.id = 1' => [['a' => 'star', 'b' => 'dot', 'value' => 9]],
            'SELECT {o}.data.client, {o}.data.to.zip FROM {o} WHERE {o}.id = 1' => [['client' => 'Ann', 'zip' => '101']],
            'SELECT o.data.client, COUNT(*) AS n FROM {o} o GROUP BY o.data.client HAVING COUNT(*) > 1' => [['client' => 'Ann', 'n' => 2]],
            'SELECT MAX(o.data.value) AS m, COUNT(DISTINCT o.data.client) AS n FROM {o} o' => [['m' => 9, 'n' => 2]],
            'SELECT o.id, ROW_NUMBER() OVER (PARTITION BY o.data.client ORDER BY o.id) AS n FROM {o} o ORDER BY o.id' => [['id' => 1, 'n' => 1], ['id' => 2, 'n' => 1], ['id' => 3, 'n' => 2], ['id' => 4, 'n' => 1]],
            'SELECT o.id, i.name, i.price FROM {o} o, UNNEST(o.data.items) AS i WHERE i.price > 5 ORDER BY o.id' => [['id' => 1, 'name' => 'ink', 'price' => 7], ['id' => 3, 'name' => 'pen', 'price' => 9]],
            'SELECT name, i.value, i.ordinality FROM {o} o, UNNEST(o.data.items) WITH ORDINALITY AS i WHERE o.id = 1 ORDER BY i.ordinality' => [['name' => 'pen', 'value' => 1, 'ordinality' => 1], ['name' => 'ink', 'value' => 2, 'ordinality' => 2]],
            'SELECT item.name, u.item.price FROM {o} o, UNNEST(o.data.items) AS u (item) WHERE o.id = 3' => [['name' => 'pen', 'price' => 9]],
            'SELECT i.name, s.value AS s FROM {o} o, UNNEST(o.data.items) AS i, UNNEST(i.sizes) AS s ORDER BY s.value' => [['name' => 'pen', 's' => 1], ['name' => 'pen', 's' => 2], ['name' => 'ink', 's' => 3]],
            'SELECT x.data.client, x.o.data.to.zip FROM (FROM {o} o WHERE o.id = 1) x' => [['client' => 'Ann', 'zip' => '101']],
            'WITH w AS (FROM {o} WHERE id = 1) SELECT a.data.to.zip, b.data.client FROM w a JOIN w b ON a.id = b.id' => [['zip' => '101', 'client' => 'Ann']],
            'SELECT o.id FROM {o} o WHERE EXISTS (FROM UNNEST(o.data.items) AS i WHERE i.price > 6) ORDER BY o.id' => [['id' => 1], ['id' => 3]],
            'SELECT data.client FROM {o} data WHERE id = 1' => [['client' => 'Ann']],
        ];

        foreach ($cases as $sql => $rows) {
            self::assertSame($rows, $db->fetchAll(Sql::select(str_replace('{o}', (string) $o, $sql))), $sql); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
        }

        // the same list by objects
        self::assertSame([['x' => 7, 'y' => null]], $db->fetchAll((new Rows())->from($o)->where($o->id->equals(1))->select(['x' => $o->data->items->at(2)->price, 'y' => $o->data->items->at(3)->price])));

        try {
            $db->fetchAll(Sql::select("SELECT o.data.items[0].price FROM {$o} o WHERE o.id = 1"));
            self::fail();
        } catch (QueryException $e) {
            self::assertStringContainsString('array element error: 0 of 2', $e->getMessage());
        }

        foreach ([
            'SELECT o.data.cleint FROM {o} o' => 'has no member "cleint" described, only client',
            'SELECT o.raw.client FROM {o} o' => 'What this JSON holds is not described',
            'SELECT o.id.client FROM {o} o' => 'this is not JSON',
            'SELECT z.data.client FROM {o} o' => 'No source named "z"',
            'SELECT data.id FROM {o} data' => 'may be the column "id" of "data" and the member "id" of the column "data"',
            "UPDATE {o} SET data.cleint = 'x'" => 'has no member "cleint" described, only client',
            "UPDATE {o} SET raw.client = 'x'" => 'not described',
            "UPDATE {o} SET id.client = 'x'" => '"id" is not a column of JSON',
            "UPDATE {o} SET data.client = 'x', data.client = 'y'" => '"client" is given twice',
            "UPDATE {o} SET data.to.zip = 'x', data.to = NULL" => '"to" is given twice',
            "UPDATE {o} SET data = NULL, data.client = 'y'" => '"data" is given twice',
            "UPDATE {o} SET data.client = 'y', data = NULL" => '"data" is given twice',
            'UPDATE {o} SET data.client = 5' => '"client" is string, integer is given',
            "UPDATE {o} SET data.value = 'five'" => '"value" is integer, string is given',
            "UPDATE {o} SET data.items.name = 'x'" => '"items" is a list',
            "UPDATE {o} SET data.items[0].name = 'x'" => 'counted from 1',
            "UPDATE {o} SET data.to[1] = 'x'" => '"to" is an object',
            'UPDATE {o} SET data.client.x = 1' => '"client" is not JSON',
            "UPDATE {o} data SET data.id = 1" => 'may be the column "id" of "data" and the member "id" of the column "data"',
        ] as $sql => $message) {
            try {
                Sql::statement(str_replace('{o}', (string) $o, $sql)); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
                self::fail($sql);
            } catch (SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        $db->execute(new DropTable([$o]));
    }

    #[TestDox('A key and an index of JSON are counted; -> binds tighter than operators')]
    public function testJsonComputedPath(): void
    {
        $db = $this->db ?? self::fail();
        $t = new Table('j_path', columns: ['id' => Column::integer(), 'n' => Column::integer()->nullable(), 'lang' => Column::varchar(20)->nullable(), 'doc' => Column::json(), 'data' => Column::json(['names' => Column::json(), 'items' => Column::array(Column::integer())])]);
        $db->execute(new DropTable([$t], ifExists: true));
        $db->execute(new CreateTable($t));
        $doc = '{"price_en": 5, "price_de": 7, "$x": 1, "a\"b": 2, "list": [10, 20, 30], "one": 4}';

        foreach ([[1, 0, 'en'], [2, 2, 'de'], [3, 3, 'a"b'], [4, -1, '$x'], [5, null, null]] as [$id, $n, $lang]) {
            $db->execute((new Rows())->insert($t, ['id' => $id, 'n' => $n, 'lang' => $lang, 'doc' => $doc, 'data' => '{"names": {"en": "One", "de": "Eins"}, "items": [1]}']));
        }

        $read = static fn (SelectQuery $q, array $bind = []): array => array_map(static fn (array $r): mixed => is_string($r['x']) && is_numeric($r['x']) ? (float) $r['x'] : $r['x'], $db->fetchAll($q, $bind));
        $of = static fn (AbstractType $x): SelectQuery => (new Rows())->from($t)->orderBy($t->id)->select(['x' => $x]);

        foreach ([
            [[5, 7, null, null, null], $of($t->doc->get(Sql::value('price_')->concat($t->lang))->number()), "CAST(t.doc -> ('price_' || t.lang) AS numeric)"],
            [[null, null, 2, 1, null], $of($t->doc->get($t->lang)->number()), 'CAST(t.doc -> t.lang AS numeric)'],
            [[10, 30, null, null, null], $of($t->doc->get('list', $t->n)->number()), "CAST(t.doc -> 'list' -> t.n AS numeric)"],
            [[null, 20, 30, null, null], $of($t->doc->get('list', $t->n->minus(1))->number()), "CAST(t.doc -> 'list' -> (t.n - 1) AS numeric)"],
            [[null, null, null, null, null], $of($t->doc->get('one', $t->n)->number()), "CAST(t.doc -> 'one' -> t.n AS numeric)"],
            [['One', 'Eins', null, null, null], $of($t->data->names->column($t->lang, Column::text())), null],
        ] as $i => [$rows, $query, $sql]) {
            self::assertEquals($rows, $read($query), (string) $i);

            if ($sql !== null) {
                self::assertEquals($rows, $read(Sql::select("SELECT $sql AS x FROM {$t} t ORDER BY t.id")), $sql); // @phpstan-ignore preparer.rawInterpolation (the test passes strings through)
            }
        }

        // tighter than || and =: what PostgreSQL would read as a key 'price_en' || '!'
        self::assertSame([['id' => 1]], $db->fetchAll(Sql::select("SELECT id FROM {$t} WHERE id = 1 AND doc -> 'price_en' = CAST('5' AS json) AND doc -> 'list' -> 0 = doc -> 'list' -> n")));
        self::assertSame(
            ['a' => [10, 20, 30, 5], 'b' => 5],
            array_map(static fn (mixed $v): mixed => json_decode((string) $v), $db->fetchOne(Sql::select("SELECT doc -> 'list' || doc -> 'price_en' AS a, doc -> 'price_en' AS b FROM {$t} WHERE id = 1")) ?? []),
        );
        // given when it is run; -1 is not the last one
        $given = (new Rows())->from($t)->where($t->id->equals(1))->select(['x' => $t->doc->get(Sql::param('k', SqlType::String), Sql::param('i', SqlType::Integer))->number()]);
        self::assertEquals([[20], [null], [null]], [$read($given, ['k' => 'list', 'i' => 1]), $read($given, ['k' => 'list', 'i' => -1]), $read($given, ['k' => 'no', 'i' => 0])]);
        $db->execute(new DropTable([$t]));

        foreach ([
            'an index is a whole number; numeric is given' => fn () => $t->doc->get($t->n->divide(2)),
            'Say its type' => fn () => Sql::select("SELECT o.doc -> o.k AS x FROM orders o"),
            "->> gives the text" => fn () => Sql::select("SELECT doc ->> 'a' AS x FROM {$t}"),
            'a path in MySQL' => fn () => Sql::select("SELECT doc -> '\$.a' AS x FROM {$t}"),
            'counts from 0' => fn () => Sql::select("SELECT doc -> -1 AS x FROM {$t}"),
        ] as $message => $do) {
            try {
                $do();
                self::fail($message);
            } catch (\InvalidArgumentException|SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    #[TestDox('Whether JSON has all of another in it, as @> of PostgreSQL answers')]
    public function testJsonContains(): void
    {
        $db = $this->db ?? self::fail();
        $t = new Table('j_has', columns: [
            'id' => Column::integer(), 'raw' => Column::json()->nullable(), 'name' => Column::varchar(20)->nullable(),
            'data' => Column::json(['vip' => Column::boolean(), 'day' => Column::date(), 'p' => Column::decimal(10, 2), 'to' => Column::json(['city' => Column::text()]), 'tags' => Column::array(Column::text()), 'days' => Column::array(Column::date()), 'items' => Column::array(Column::json(['price' => Column::integer(), 'name' => Column::text()]))])->nullable(),
        ]);
        $db->execute(new DropTable([$t], ifExists: true));
        $db->execute(new CreateTable($t));
        $values = ['1', '1.0', '2', '"a"', '"1"', 'true', 'null', '[]', '{}', '[1]', '[1,2]', '[2,1]', '[1,1]', '[[1]]', '[[1,2]]', '[[1],[2]]', '[1,[2]]', '["a"]', '["A"]', '{"a":1}', '{"a":1,"b":2}', '{"A":1}',
            '{"a":{}}', '{"a":[]}', '{"a":[1]}', '{"a":[1,2]}', '{"a":null}', '{"a":{"b":1,"c":2}}', '{"a":{"b":1}}', '[{"a":1}]', '[{"a":1,"b":2}]', '[{"a":1},{"b":2}]', '{"a":[{"x":1,"y":2}]}', '{"a":[{"x":1}]}',
            '[null]', '[[]]', '[{}]', '[[[1]],{"a":[[2]]}]', '[{"a":[[2]]}]', '{"q\"\\\\.$ ы":[1]}', '{"q\"\\\\.$ ы":[1,"\'"]}'];
        $db->execute(new InsertQuery($t, new Values(...array_map(static fn (int $i, string $v): array => ['id' => $i, 'raw' => $v], array_keys($values), $values))));

        // the answers are counted here, by the rules of PostgreSQL: that they are its own, PostgreSQL itself says in this test
        $has = static function (mixed $a, mixed $b, bool $top = true) use (&$has): bool {
            if ($b instanceof \stdClass) {
                return $a instanceof \stdClass && array_filter(get_object_vars($b), static fn (mixed $v, string $k): bool => !property_exists($a, $k) || !$has($a->$k, $v, false), ARRAY_FILTER_USE_BOTH) === [];
            }

            if (is_array($b)) {
                return is_array($a) && array_filter($b, static fn (mixed $v): bool => array_filter($a, static fn (mixed $x): bool => $has($x, $v, false)) === []) === [];
            }

            return is_array($a) ? $top && array_filter($a, static fn (mixed $x): bool => $has($x, $b, false)) !== []
                : !$a instanceof \stdClass && (is_numeric($a) && !is_string($a) && is_numeric($b) && !is_string($b) ? (float) $a === (float) $b : $a === $b);
        };

        foreach ($values as $what) {
            $expected = array_keys(array_filter($values, static fn (string $v): bool => $has(json_decode($v), json_decode($what))));
            $found = (new Rows())->from($t)->where($t->raw->contains(new JsonType(new Call(Func::Cast, SqlType::Json, SqlType::Json->value, new Literal($what, SqlType::String)))))->orderBy($t->id)->select(['id' => $t->id]);
            self::assertSame($expected, array_column($db->fetchAll($found), 'id'), $what);
        }

        // NULL in, NULL out; not found is false, not NULL
        $db->execute((new Rows())->insert($t, ['id' => 100]));
        self::assertSame(['a' => null], $db->fetchOne(Sql::select("SELECT raw @> CAST('1' AS json) AS a FROM {$t} WHERE id = 100")));
        self::assertSame(['a' => true], $db->fetchOne(Sql::select("SELECT NOT (raw @> CAST('{\"a\": {\"b\": 5}}' AS json)) AS a FROM {$t} WHERE id = 0")));

        $db->execute((new Rows())->from($t)->delete($t));
        $db->execute((new Rows())->insert($t, ['id' => 1, 'name' => 'Haifa', 'data' => $doc = Sql::json(['vip' => true, 'day' => '2026-01-02', 'p' => 1.5, 'to' => ['city' => 'Haifa', 'zip' => 1], 'tags' => ['new', 'big'], 'days' => ['2026-01-02', '2026-01-03'], 'items' => [['price' => 5, 'name' => 'Tea'], ['price' => 7]]])]));
        $d = $t->data;
        $rows = (new Rows())->from($t);

        foreach ([
            [true, $d->contains(['vip' => true, 'to' => ['city' => 'Haifa']])], [false, $d->contains(['vip' => false])],
            [true, $d->contains(['day' => new DateTimeImmutable('2026-01-02 10:00'), 'p' => '1.50'])], [false, $d->contains(['day' => new DateTimeImmutable('2026-01-03')])],
            [true, $d->contains(['tags' => ['big'], 'days' => [new DateTimeImmutable('2026-01-03')]])], [false, $d->contains(['tags' => ['big', 'old']])],
            [true, $d->contains(['items' => [['price' => 7], ['name' => 'Tea']]])], [false, $d->contains(['items' => [['price' => 7, 'name' => 'Tea']]])],
            [true, $d->contains(['to' => ['city' => $t->name]])], [false, $d->contains(['to' => ['city' => $t->name->lower()]])],
            [true, $d->contains([])], [true, $d->to->contains(['city' => 'Haifa'])], [true, $d->get('tags')->contains('new')], [false, $d->get('tags')->contains('ne')],
            [true, Sql::jsonObject(['n' => $rows->count(), 'x' => 1])->contains(['n' => 1])], [true, $doc->contains(['p' => 1.5])],
        ] as $i => [$is, $asked]) {
            self::assertSame(['x' => $is], $db->fetchOne($rows->select(['x' => $asked])), (string) $i);
        }

        self::assertSame([['id' => 1]], $db->fetchAll(Sql::select("SELECT id FROM {$t} WHERE data @> JSON_OBJECT('to' VALUE JSON_OBJECT('city' VALUE name)) AND data @> CAST('{\"tags\": [\"new\"]}' AS json) AND NOT data @> CAST('{\"tags\": [\"old\"]}' AS json)")));

        // JSON of a column has no members known before
        $whole = $rows->select(['x' => $t->data->contains($t->data)]);

        try {
            self::assertSame(['x' => true], $db->fetchOne($whole));
            self::assertTrue($this instanceof PostgresFunctionsTest);
        } catch (PlacementException $e) {
            self::assertStringContainsString('looked for by its members', $e->getMessage());
        }

        $db->execute(new DropTable([$t]));

        foreach ([
            'has no member "vpi" described' => fn () => $d->contains(['vpi' => true]),
            '"vip" is boolean, string is given' => fn () => $d->contains(['vip' => 'yes']),
            '"tags" is a list, string is given' => fn () => $d->contains(['tags' => 'new']),
            'What JSON contains is JSON' => fn () => Sql::select("SELECT id FROM {$t} WHERE data @> 'a'"),
        ] as $message => $do) {
            try {
                $do();
                self::fail($message);
            } catch (\InvalidArgumentException|SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    #[TestDox('Members and elements of JSON set, the rest left as it was: by merge([…]) and by SET data.to.zip = x')]
    public function testJsonSet(): void
    {
        $db = $this->db ?? self::fail();
        $o = new Table('j_set', columns: [
            'id' => Column::integer(), 'n' => Column::integer()->nullable(), 'lang' => Column::text()->nullable(), 'raw' => Column::json()->nullable(),
            'data' => Column::json([
                'client' => Column::text(), 'q"\\.$' => Column::text(), 'vip' => Column::boolean(), 'n' => Column::integer(), 'p' => Column::decimal(10, 2), 'f' => Column::double(),
                'd' => Column::date(), 'at' => Column::timestamp(), 'tz' => Column::timestampTz(), 'u' => Column::uuid(), 't' => Column::time(), 'long' => Column::duration(), 'e' => Column::enum(['new', 'old']),
                'tags' => Column::array(Column::text()), 'days' => Column::array(Column::date()), 'any' => Column::json(),
                'to' => Column::json(['city' => Column::text(), 'zip' => Column::text(), 'geo' => Column::json(['x' => Column::integer(), 'y' => Column::integer()])]),
                'items' => Column::array(Column::json(['name' => Column::text(), 'price' => Column::integer(), 'day' => Column::date()])),
            ])->nullable(),
        ]);
        $db->execute(new DropTable([$o], ifExists: true));
        $db->execute(new CreateTable($o));
        $read = static fn (mixed $json): mixed => is_string($json) ? json_decode($json, false, flags: JSON_THROW_ON_ERROR) : $json;
        $ann = '{"client": "Ann", "keep": 1.50, "to": {"city": "Haifa", "zip": "1"}, "items": [{"name": "Tea", "price": 5}, {"name": "Cup", "price": 7}]}';
        $d = $o->data;

        // what it was, what is set by objects, the same by a string (null — it has no such), what it became
        $cases = [
            [$ann, ['client' => 'x', 'to' => ['zip' => '5'], 'items' => [1 => ['price' => 10]]], "data.client = 'x', data.to.zip = '5', data.items[1].price = 10",
                '{"client": "x", "keep": 1.50, "to": {"city": "Haifa", "zip": "5"}, "items": [{"name": "Tea", "price": 10}, {"name": "Cup", "price": 7}]}'],
            [null, ['client' => 'x', 'to' => ['geo' => ['x' => 1, 'y' => 2]]], "data.client = 'x', {o}.data.to.geo.x = 1, data.to.geo.y = 2", '{"client": "x", "to": {"geo": {"x": 1, "y": 2}}}'],
            ['null', ['client' => 'x'], "data.client = 'x'", '{"client": "x"}'],
            ['{"to": null}', ['to' => ['zip' => '5']], "data.to.zip = '5'", '{"to": {"zip": "5"}}'],
            ['{"client": "a", "to": {"zip": "1"}}', ['client' => null, 'to' => null], 'data.client = NULL, data.to = NULL', '{"client": null, "to": null}'],
            ['{"to": {"city": "Haifa"}}', ['to' => Sql::json(['zip' => '5'])], "data.to = CAST('{\"zip\": \"5\"}' AS json)", '{"to": {"zip": "5"}}'],
            ['{"q\"\\\\.$": "a", "client": "b"}', ['q"\\.$' => "c'd"], "data.\"q\"\"\\.$\" = 'c''d'", '{"q\"\\\\.$": "c\'d", "client": "b"}'],
            // the values are what they were before, whatever the order
            ['{"client": "a", "to": {"city": "b"}}', ['client' => $d->to->city, 'to' => ['city' => $d->client]], 'data.client = data.to.city, data.to.city = data.client', '{"client": "b", "to": {"city": "a"}}'],
            // which element, is said by the row: n is 2
            [$ann, ['items' => ["{$o->n}" => ['price' => 1], "{$o->n->minus(1)}" => ['price' => $d->items->at(2)->price]]], 'data.items[n].price = 1, data.items[n - 1].price = data.items[2].price',
                '{"client": "Ann", "keep": 1.50, "to": {"city": "Haifa", "zip": "1"}, "items": [{"name": "Tea", "price": 7}, {"name": "Cup", "price": 1}]}'],
            ['{"items": [{}, {}]}', ['items' => [2 => ['price' => 1], "{$o->n}" => ['name' => 'x']]], "data.items[2].price = 1, data.items[n].name = 'x'", '{"items": [{}, {"price": 1, "name": "x"}]}'],
            ['{"items": [1, {}]}', ['items' => [1 => null, 2 => ['price' => 1]]], 'data.items[1] = NULL, data.items[2].price = 1', '{"items": [null, {"price": 1}]}'],
            // a name out of a column: lang is de
            ['{"any": {"a": 1}}', ['any' => ["{$o->lang}" => 'x', 'b' => ['c' => true, 'l' => [1, [2], ['z' => null]]]]], null, '{"any": {"a": 1, "de": "x", "b": {"c": true, "l": [1, [2], {"z": null}]}}}'],
            ['{}', ["{$o->lang->concat('_x')}" => 1, 'client' => 'y'], null, '{"de_x": 1, "client": "y"}'],
            // lists are written whole
            ['{"tags": ["a", "b"], "items": [{"name": "x"}]}', ['tags' => ['c', null], 'items' => [['name' => 'y', 'day' => new DateTimeImmutable('2026-01-02 23:00')], []], 'days' => []],
                null, '{"tags": ["c", null], "items": [{"name": "y", "day": "2026-01-02"}, {}], "days": []}'],
            ['{"tags": ["a", "b"]}', ['tags' => [2 => 'c'], 'days' => [new DateTimeImmutable('2026-01-02')]], "data.tags[2] = 'c', data.days = ARRAY[DATE '2026-01-02']", '{"tags": ["a", "c"], "days": ["2026-01-02"]}'],
            // every type, as it is read
            ['{}', ['vip' => true, 'n' => 5, 'p' => '4.80', 'f' => 0.5, 'd' => new DateTimeImmutable('2026-01-02'), 'u' => 'aaaaaaaa-0000-0000-0000-000000000001', 't' => '10:20:30', 'e' => 'old', 'long' => new DateInterval('PT1H')],
                "data.vip = TRUE, data.n = 5, data.p = '4.80', data.f = 0.5, data.d = '2026-01-02', data.u = 'aaaaaaaa-0000-0000-0000-000000000001', data.t = '10:20:30', data.e = 'old', data.long = INTERVAL '1:00:00' HOUR TO SECOND",
                '{"vip": true, "n": 5, "p": 4.80, "f": 0.5, "d": "2026-01-02", "u": "aaaaaaaa-0000-0000-0000-000000000001", "t": "10:20:30", "e": "old", "long": "PT1H"}'],
            ['{"n": 5}', ['n' => $d->n->plus(1), 'p' => $o->n, 'client' => $o->lang->concat('!')], "data.n = data.n + 1, data.p = n, data.client = lang || '!'", '{"n": 6, "p": 2.00, "client": "de!"}'],
        ];
        $put = static fn (?string $doc) => $db->execute((new Rows())->insert($o, ['id' => 1, 'n' => 2, 'lang' => 'de', 'data' => $doc]));

        foreach ($cases as $i => [$was, $set, $sql, $became]) {
            foreach ([(new Rows())->from($o)->update($o, ['data' => $d->merge($set)]), ...($sql === null ? [] : [Sql::statement(str_replace('{o}', 'j_set', "UPDATE {$o} SET $sql"))])] as $way => $update) { // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
                $db->execute((new Rows())->from($o)->delete($o));
                $put($was);
                // as a value it is the same
                $value = $way === 0 ? $db->fetchValue((new Rows())->from($o)->select(['x' => $d->merge($set)])) : null;
                $db->execute($update);
                $now = $db->fetchValue((new Rows())->from($o)->select(['x' => $d]));
                self::assertEquals($read($became), $read($now), "$i $way");
                self::assertEquals($read($became), $read($value ?? $now), "$i value");
            }
        }

        // what is set is read back
        $db->execute((new Rows())->from($o)->update($o, ['data' => $d->merge(['at' => new DateTimeImmutable('2026-01-02 03:04:05'), 'tz' => new DateTimeImmutable('2026-01-02T03:04:05+02:00'), 'p' => '1.5'])]));
        self::assertSame(
            ['h' => 3, 'e' => 1767315845, 'p' => '1.50', 'c' => 'z'],
            $db->fetchOne((new Rows())->from($o)->select(['h' => $d->at->extract(DatePart::Hour), 'e' => $d->tz->extract(DatePart::Epoch), 'p' => $d->p, 'c' => $d->merge(['client' => 'z'])->client])),
        );
        // JSON that is not described
        $db->execute((new Rows())->from($o)->update($o, ['raw' => $o->raw->merge(['a' => ['b' => 1, 'c' => [1, 2]], 'x' => 's'])]));
        $db->execute((new Rows())->from($o)->update($o, ['raw' => $o->raw->merge(['a' => ['b' => 2.5]])->merge(['y' => Sql::param('y', SqlType::Integer), 'x' => Sql::param('x')])]), ['y' => 7, 'x' => 't']);
        self::assertEquals($read('{"a": {"b": 2.5, "c": [1, 2]}, "x": "t", "y": 7}'), $read($db->fetchValue((new Rows())->from($o)->select(['x' => $o->raw]))));
        // a value of all the rows, inside
        $put(null);
        $all = (new Rows())->from($o);
        self::assertEquals($read('{"a": {"n": 2, "s": 4}}'), $read($db->fetchValue($all->select(['x' => Sql::json(['a' => ['n' => 0]])->merge(['a' => ['n' => $all->count(), 's' => $all->sum($o->n)]])]))));

        $db->execute((new Rows())->from($o)->delete($o));

        // on conflict, and in MERGE
        $k = new Table('j_set_k', columns: ['id' => Column::integer()->primaryKey(), 'data' => Column::json(['a' => Column::integer(), 'b' => Column::integer()])]);
        $db->execute(new DropTable([$k], ifExists: true));
        $db->execute(new CreateTable($k));

        foreach ([1, 2, 3] as $n) {
            $insert = (new Rows())->insert($k, ['id' => 1, 'data' => Sql::json(['a' => $n])]);
            $db->execute($insert->onConflictUpdate(['id'], ['data' => $k->data->merge(['b' => $k->data->a->plus($k->excluded()->data->a)])]));
        }

        $db->execute(Sql::statement("MERGE INTO {$k} k USING (VALUES (1, 9)) AS d (id, n) ON d.id = k.id WHEN MATCHED THEN UPDATE SET data.a = d.n"));
        self::assertEquals($read('{"a": 9, "b": 4}'), $read($db->fetchValue((new Rows())->from($k)->select(['x' => $k->data]))));
        $db->execute(new DropTable([$k]));

        // what is not there, or is of another kind, fails and changes nothing
        foreach ([
            ['{"items": [{}]}', ['items' => [2 => ['price' => 1]]], 'there is no element 2 of 1'],
            ['{"items": [{}]}', ['items' => [2 => null]], 'there is no element 2 of 1'],
            ['{}', ['items' => [1 => ['price' => 1]]], 'there is no element 1 of 0'],
            [null, ['items' => [1 => ['price' => 1]]], 'there is no element 1 of 0'],
            ['{"items": {"a": 1}}', ['items' => [1 => ['price' => 1]]], 'there is no element 1 of 0 in JSON that is object'],
            ['{"items": [{}, {}]}', ['items' => ["{$o->n->minus(2)}" => ['price' => 1]]], 'there is no element 0 of 2'],
            ['{"items": [{}, {}]}', ['items' => ["{$o->n->minus($o->n)->minus(1)}" => ['price' => 1]]], 'there is no element -1 of 2'],
            ['{"items": [{}, {}]}', ['items' => ["{$o->n->nullIf(2)}" => ['price' => 1]]], 'there is no element NULL of 2'],
            ['{"to": "Haifa"}', ['to' => ['zip' => '5']], 'a member is set in JSON that is string'],
            ['[1]', ['client' => 'x'], 'a member is set in JSON that is array'],
            ['{"any": {}}', ['any' => ["{$o->lang->nullIf('de')}" => 1]], 'a name is NULL'],
        ] as [$was, $set, $message]) {
            $db->execute((new Rows())->from($o)->delete($o));
            $put($was);

            try {
                $db->execute((new Rows())->from($o)->update($o, ['data' => $d->merge($set)]));
                self::fail($message);
            } catch (QueryException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }

            self::assertEquals($read($was), $read($db->fetchValue((new Rows())->from($o)->select(['x' => $d]))));
        }

        $db->execute(new DropTable([$o]));

        foreach ([
            '"cleint" described, only client' => fn () => $d->merge(['cleint' => 'x']),
            '"to" has no member "x" described' => fn () => $d->merge(['to' => ['x' => 1]]),
            '"items[1]" has no member "x" described' => fn () => $d->merge(['items' => [['x' => 1]]]),
            '"n" is integer, string is given' => fn () => $d->merge(['n' => '5']),
            '"n" is integer, numeric is given' => fn () => $d->merge(['n' => $d->p]),
            '"e" is one of new, old, string is given' => fn () => $d->merge(['e' => 'odd']),
            '"client" is not JSON inside' => fn () => $d->merge(['client' => ['a' => 1]]),
            '"to" is an object, string is given' => fn () => $d->merge(['to' => 'x']),
            '"tags" is a list, string is given' => fn () => $d->merge(['tags' => 'x']),
            'counted from 1' => fn () => $d->merge(['items' => [-1 => null]]),
            '"items" is a list: its elements are named by numbers' => fn () => $d->merge(['items' => ['a' => null]]),
            'What the empty array of "any" is' => fn () => $d->merge(['any' => []]),
            'a list is joined as JSON' => fn () => $o->raw->merge([1, 2]),
            'The key 2 in' => fn () => $o->raw->merge([2 => 'x']),
            'alone in it' => fn () => $d->merge(["{$o->lang}_x" => 1]),
            'A key is a text' => fn () => $d->merge(['any' => ["{$d->d}" => 1]]),
            'DEFAULT is of a column' => fn () => $d->merge(['client' => Sql::default()]),
        ] as $message => $do) {
            try {
                $do();
                self::fail($message);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    #[TestDox('JSON described as columns are: members of every type, objects in objects, lists of objects as rows')]
    public function testJsonMembers(): void
    {
        $db = $this->db ?? self::fail();
        $o = new Table('j_orders', columns: [
            'id' => Column::integer()->notNull(),
            'data' => Column::json([
                'client' => Column::json(['name' => Column::text(), 'vip' => Column::boolean()]),
                'n' => Column::integer(), 'p' => Column::decimal(10, 2), 'f' => Column::double(), 'd' => Column::date(), 'at' => Column::timestamp(), 'tz' => Column::timestampTz(),
                'u' => Column::uuid(), 't' => Column::time(), 'long' => Column::duration(), 'e' => Column::enum(['new', 'old']), 'tags' => Column::array(Column::text()),
                'items' => Column::array(Column::json(['name' => Column::text(), 'price' => Column::decimal(10, 2), 'sizes' => Column::array(Column::integer())])),
            ])->nullable(),
        ]);
        $db->execute(new DropTable([$o], ifExists: true));
        $db->execute(new CreateTable($o));
        $full = '{"client":{"name":"Ann","vip":true},"n":5,"p":12.50,"f":0.1,"d":"2026-01-02","at":"2026-01-02T03:04:05.5","tz":"2026-01-02T03:04:05+02:00","u":"AAAAAAAA-0000-0000-0000-000000000001",'
            . '"t":"10:20:30","long":"PT1H","e":"new","tags":["a",null],"items":[{"name":"pen","price":1.5,"sizes":[1,2]},{"name":"ink","price":12345678.91},null]}';

        foreach ([$full, '{"client":null,"n":null,"tags":null,"items":[]}', null, '{}'] as $i => $doc) {
            $db->execute((new Rows())->insert($o, ['id' => $i, 'data' => $doc]));
        }

        $d = $o->data;
        $rows = fn (): Rows => (new Rows())->from($o)->orderBy($o->id);
        $read = $db->fetchAll($rows()->select([
            'name' => $d->client->name, 'vip' => $d->client->vip, 'n' => $d->n, 'p' => $d->p, 'f' => $d->f, 'u' => $d->u, 't' => $d->t, 'e' => $d->e, 'tags' => $d->tags,
            'd' => $d->d->extract(DatePart::Day), 'at' => $d->at->extract(DatePart::Microsecond), 'tz' => $d->tz->extract(DatePart::Epoch), 'long' => $d->long->equals(new DateInterval('PT1H')), 'items' => $d->items->count(),
        ]));
        $empty = array_fill_keys(array_keys($read[0]), null);
        self::assertEquals([
            ['name' => 'Ann', 'vip' => true, 'n' => 5, 'p' => '12.50', 'f' => 0.1, 'u' => 'aaaaaaaa-0000-0000-0000-000000000001', 't' => '10:20:30', 'e' => 'new', 'tags' => ['a', null],
                'd' => 2, 'at' => 500000, 'tz' => 1767315845, 'long' => true, 'items' => 3],
            ['items' => 0] + $empty, $empty, $empty,
        ], $read);

        $item = Unnest::of($d->items);
        self::assertSame(
            [['id' => 0, 'i' => 1, 'name' => 'pen', 'price' => '1.50'], ['id' => 0, 'i' => 2, 'name' => 'ink', 'price' => '12345678.91'], ['id' => 0, 'i' => 3, 'name' => null, 'price' => null]],
            $db->fetchAll($rows()->from($item)->orderBy($item->ordinality())->select(['id' => $o->id, 'i' => $item->ordinality(), 'name' => $item->value()->name, 'price' => $item->value()->price])),
        );
        self::assertSame(['x' => 'ink', 's' => 2], $db->fetchOne($rows()->where($o->id->equals(0))->select(['x' => $d->items->at(2)->name, 's' => $d->items->at(1)->sizes->at(2)])));
        self::assertSame([['id' => 0]], $db->fetchAll($rows()->where($d->client->name->equals('Ann'))->where($d->p->greater('12.4'))->select(['id' => $o->id])));
        self::assertSame([['id' => 0]], $db->fetchAll(Sql::select("SELECT id FROM {$o} WHERE {$d->client->name} LIKE 'A%' ORDER BY {$d->n}")));

        $by = (new Rows())->from($o)->groupBy($d->client->name)->orderBy($d->client->name, nulls: Nulls::First);
        self::assertSame([['name' => null, 'n' => 3], ['name' => 'Ann!', 'n' => 1]], $db->fetchAll($by->select(['name' => $d->client->name->concat('!'), 'n' => $by->count()])));

        // through a subquery; said where it is read
        $sub = (new Rows())->from($o)->where($o->id->equals(0));
        self::assertSame(['x' => 'Ann'], $db->fetchOne((new Rows())->from($sub)->select(['x' => $sub->of($o)->data->client->name])));
        $plain = new Table('j_orders');
        $said = $plain->column('data', Column::json())->column('client', Column::json(['name' => Column::text()]))->name;
        self::assertSame(['x' => 'Ann'], $db->fetchOne((new Rows())->from($plain)->where($plain->getInteger('id')->equals(0))->select(['x' => $said])));

        foreach (['name' => Column::integer(), 'vip' => Column::text()] as $member => $type) {
            try {
                $db->fetchAll((new Rows())->from($o)->select(['x' => $d->get('client')->column($member, $type)]));
                self::fail($member);
            } catch (QueryException $e) {
                self::assertStringContainsString('cannot read JSON as ', $e->getMessage());
            }
        }

        foreach ([
            'has no member "nmae" described, only name, vip' => static fn () => $d->client->__get('nmae'),
            'is described with another type' => static fn () => $d->column('n', Column::text()),
            'An array of JSON is read' => static fn () => $d->items->equals($d->items),
            'an array of JSON is JSON itself' => static fn () => new Table('x', columns: ['a' => Column::array(Column::json())]),
        ] as $message => $wrong) {
            try {
                $wrong();
                self::fail($message);
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        $db->execute(new DropTable([$o]));
    }

    /**
     * @return Table<array{id: Column<\EugeneErg\Preparer\Type\NumericType>, doc: Column<\EugeneErg\Preparer\Type\JsonType>,
     *     text: Column<\EugeneErg\Preparer\Type\StringType>}>
     */
    private function jsonTable(): Table
    {
        self::assertNotNull($this->db);
        $t = new Table('j_rows', columns: ['id' => Column::integer()->primaryKey(), 'doc' => Column::json(), 'text' => Column::text()]);
        $this->db->execute(new DropTable([$t], ifExists: true));
        $this->db->execute(new CreateTable($t));

        foreach ([
            1 => '{"user": {"age": 18, "name": "Ann", "tags": ["a", "b"]}, "ok": true}',
            2 => '{"user": {"age": "18", "name": 5}, "ok": null}',
            3 => '{"user": {"age": 30.5}}',
        ] as $id => $json) {
            $this->db->execute(Sql::insert("INSERT INTO j_rows (id, doc, text) VALUES (:id, :doc, :text)"), ['id' => $id, 'doc' => $json, 'text' => $json]);
        }

        return $t;
    }

    #[TestDox('CURRENT_USER is who the database says, a text like others: compared by case, a default, read back')]
    public function testCurrentUser(): void
    {
        $db = $this->db ?? self::fail();
        $name = $db->fetchValue((new Rows())->select(['x' => Sql::currentUser()]));
        self::assertIsString($name);
        self::assertMatchesRegularExpression($this instanceof MySqlFunctionsTest ? '/^[^@]+@[^@]+$/' : '/^[^@]+$/', $name);
        self::assertSame($name, $db->fetchValue(Sql::statement('SELECT CURRENT_USER AS x')));

        $t = new Table('t_whose', columns: ['id' => Column::integer(), 'owner' => Column::text()->default(Sql::currentUser())]);
        $db->execute(new DropTable([$t], ifExists: true));
        $db->execute(new CreateTable($t));
        $read = $db->schema()->table('t_whose') ?? self::fail();
        $made = $db->compile(new CreateTable($read))->sql;
        $db->execute(new DropTable([$t]));
        $db->execute(new CreateTable($read));
        self::assertSame($made, $db->compile(new CreateTable($db->schema()->table('t_whose')))->sql);

        $db->execute((new Rows())->insert($t, ['id' => 1]));
        $db->execute((new Rows())->insert($t, ['id' => 2, 'owner' => strtoupper($name)]));
        self::assertSame([['id' => 1, 'x' => $name . '!']], $db->fetchAll((new Rows())->from($t)->where($t->owner->equals(Sql::currentUser()))->select(['id' => $t->id, 'x' => Sql::currentUser()->concat('!')])));
        self::assertFalse($db->fetchValue((new Rows())->select(['x' => Sql::currentUser()->equals(strtoupper($name))])));
        $db->execute(new DropTable([$t]));
    }

    /** @return list<array<string, mixed>> numbers as floats and dates as text, so both databases compare alike */
    private function rows(SelectQuery $q): array
    {
        self::assertNotNull($this->db);

        return array_map(static fn (array $row): array => array_map(static fn (mixed $v): mixed => match (true) {
            $v instanceof DateTimeInterface => $v->format('Y-m-d H:i:s'),
            is_int($v), is_float($v) => (float) $v,
            is_string($v) && is_numeric($v) && !str_starts_with($v, '0') || $v === '0' => (float) $v,
            default => $v,
        }, $row), $this->db->fetchAll($q));
    }
}
