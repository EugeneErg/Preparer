<?php

declare(strict_types=1);

namespace Tests\Integration;

use DateInterval;
use DateTimeImmutable;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Enum\DatePart;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Enum\TimeUnit;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Unnest;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\StringType;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Tests\Connection;

/** Times of day are the same in both databases (docs/functions.md, Times of day). */
abstract class TimesResultsTestCase extends TestCase
{
    private ?Connection $db = null;

    private ?Table $shops = null;

    abstract protected static function dsn(): string;

    protected function setUp(): void
    {
        $dsn = getenv(static::dsn());

        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $this->db = new Connection(new PDO($dsn));
        $this->shops = new Table('t_shops', columns: [
            'id' => Column::integer(),
            'opens' => Column::time(),
            'closes' => Column::of(ColumnType::time(6))->nullable(),
            'made' => Column::timestamp(),
            'n' => Column::integer(),
        ]);
        $this->db->execute(new DropTable([$this->shops], ifExists: true));
        $this->db->execute(new CreateTable($this->shops));
        $this->db->execute((new Rows())->insert($this->shops, ['id' => 1, 'opens' => '09:30', 'closes' => '18:00:00.5', 'made' => new DateTimeImmutable('2026-01-02 23:30:15.25'), 'n' => 2]));
        $this->db->execute((new Rows())->insert($this->shops, ['id' => 2, 'opens' => Sql::currentTime()->minus(0, TimeUnit::Hour), 'closes' => null, 'made' => new DateTimeImmutable('2026-01-02'), 'n' => 0]));
    }

    protected function tearDown(): void
    {
        if ($this->shops !== null) {
            $this->db?->execute(new DropTable([$this->shops], ifExists: true));
        }
    }

    #[TestDox('Compared, moved around the clock, taken apart: by objects and by a string')]
    public function testValues(): void
    {
        $s = $this->shops ?? self::fail();
        [$opens, $closes, $at] = [$s->getTime('opens'), $s->getTime('closes'), $s->getDateTime('made')];
        $made = $at->time();
        $cases = [
            '09:30:00' => [$opens, 'opens'],
            '18:00:00.5' => [$closes, 'closes'],
            '23:30:15.25' => [$made, 'CAST(made AS time)'],
            '23:30:15' => [$at->to(Column::time()), 'CAST(made AS time(0))'],
            '00:30:15.25' => [$made->plus(1, TimeUnit::Hour), "CAST(made AS time) + INTERVAL '1' HOUR"],
            '01:30:15.25' => [$made->plus($s->getInteger('n'), TimeUnit::Hour), 'CAST(made AS time) + INTERVAL (n) HOUR'],
            '08:00:00' => [$opens->minus(new DateInterval('PT1H30M')), "opens - INTERVAL '1:30' HOUR TO MINUTE"],
            '23:30:00' => [$opens->minus(10, TimeUnit::Hour), "opens - INTERVAL '10' HOUR"],
            '09:30:00.000001' => [$opens->plus($at->since($at))->plus(new DateInterval('PT0S'))->plus(self::microsecond()), "opens + INTERVAL '0.000001' SECOND"],
            '10:00:00' => [Sql::value('10:00')->to(Column::time()), "TIME '10:00'"],
            '12:34:56.7' => [Sql::value('12:34:56.70')->to(Column::of(ColumnType::time(6))), "TIME '12:34:56.700'"],
            '18:00 PM' => [$closes->format('H:i A'), "CAST(closes AS text FORMAT 'HH24:MI PM')"],
            'text 09:30:00' => [(new StringType(new Literal('text ')))->concat($opens->toString()), "'text ' || CAST(opens AS text)"],
            'text 18:00:00' => [(new StringType(new Literal('text ')))->concat($closes->toString()), "'text ' || closes"],
        ];

        foreach ($cases as $expected => [$object, $string]) {
            self::assertSame([$expected, $expected], [$this->one($object), $this->one($string)], $string);
        }

        $others = [
            [9, $opens->hour(), 'EXTRACT(HOUR FROM opens)'],
            [30, $opens->minute(), 'EXTRACT(MINUTE FROM opens)'],
            [15, $made->second(), 'EXTRACT(SECOND FROM CAST(made AS time))'],
            [500000, $closes->extract(DatePart::Microsecond), 'EXTRACT(MICROSECOND FROM closes)'],
            [true, $opens->less($closes), 'opens < closes'],
            [false, $opens->less('9:30'), "opens < TIME '9:30'"],
            [true, $opens->lessOrEquals('9:30'), "opens <= '9:30'"],
            [true, $opens->equals('9:30'), "opens = TIME '09:30:00'"],
            [true, $opens->equals(new DateTimeImmutable('2020-01-01 09:30')), "opens = '09:30:00'"],
            [true, $closes->greater('18:00'), "closes > TIME '18:00'"],
            [true, $closes->greaterOrEquals('18:00:00.5'), "closes >= TIME '18:00:00.5'"],
            [true, $opens->between('9:00', $closes), "opens BETWEEN TIME '9:00' AND closes"],
            [true, $opens->in('8:00', '9:30'), "opens IN (TIME '8:00', TIME '9:30')"],
            [true, $opens->hour()->equals(9)->and($made->greater($closes)), 'EXTRACT(HOUR FROM opens) = 9 AND CAST(made AS time) > closes'],
            [null, $closes->nullIf('18:00:00.5'), "NULLIF(closes, TIME '18:00:00.5')"],
            ['0 8:30:0.500000', $closes->since($opens), 'closes - opens'],
            ['-0 8:30:0.500000', $opens->since($closes), 'opens - closes'],
            [true, Sql::currentTime()->greaterOrEquals('0:00'), "CURRENT_TIME >= TIME '0:00'"],
            [true, Sql::currentTime()->since(Sql::localTimestamp()->time())->toSeconds()->less(5), null],
        ];

        foreach ($others as [$expected, $object, $string]) {
            self::assertSame([$expected, $expected], [$this->one($object), $string === null ? $expected : $this->one($string)], (string) $string);
        }
    }

    #[TestDox('Sorted, grouped, gathered into JSON and arrays, read out of them, given as a parameter')]
    public function testAround(): void
    {
        $db = $this->db ?? self::fail();
        $s = $this->shops ?? self::fail();
        [$opens, $closes, $at] = [$s->getTime('opens'), $s->getTime('closes'), $s->getDateTime('made')];
        $rows = (new Rows())->from($s)->where($s->id->equals(1));
        $read = ['min' => '09:30:00', 'max' => '18:00:00.5', 'json' => '{"c": "18:00:00.5", "o": "09:30:00"}', 'all' => '["18:00:00.5"]', 'list' => ['09:30:00']];

        self::assertSame($read, $db->fetchOne($rows->select([
            'min' => $rows->min($opens), 'max' => $rows->max($closes), 'json' => Sql::jsonObject(['o' => $rows->min($opens), 'c' => $rows->max($closes)]),
            'all' => $rows->jsonArrayAgg($closes, [$closes]), 'list' => $rows->arrayAgg($opens),
        ])));

        $list = Sql::array($opens, $opens->plus(1, TimeUnit::Hour));
        $each = Unnest::of($list);
        self::assertSame(
            ['x' => ['09:30:00', '10:30:00'], 'at' => '10:30:00', 'later' => true, 'has' => true, 'none' => false],
            array_map(static fn (mixed $v): mixed => is_array($v) ? array_map(static fn (mixed $t): string => substr((string) $t, 0, 8), $v) : $v, (array) $db->fetchOne($rows->select([
                'x' => $list, 'at' => $list->at(2), 'later' => $opens->less($list->at(2)->to(Column::time())), 'has' => $list->has($opens), 'none' => $list->has($opens->plus(2, TimeUnit::Hour)),
            ]))),
        );
        self::assertSame(
            [['x' => '10:30:00'], ['x' => '09:30:00']],
            $db->fetchAll((new Rows())->from($s)->where($s->id->equals(1))->from($each)->orderBy($each->value(), true)->select(['x' => $each->value()])),
        );

        $by = (new Rows())->from($s)->where($s->id->equals(1))->groupBy($opens->hour())->orderBy($opens->hour());
        self::assertSame([['h' => 9, 'n' => 1]], $db->fetchAll($by->select(['h' => $opens->hour(), 'n' => $by->count()])));

        $query = (new Rows())->from($s)->where($opens->equals(Sql::param('at', SqlType::Time)))->select(['id' => $s->id, 'x' => Sql::param('at', SqlType::Time)->plus(1, TimeUnit::Hour)]);
        self::assertSame(['id' => 1, 'x' => '10:30:00'], $db->fetchOne($query, ['at' => '09:30']));

        // a table that is not described
        $plain = new Table('t_shops');
        self::assertSame(['x' => 9], $db->fetchOne((new Rows())->from($plain)->where($plain->getInteger('id')->equals(1))->select(['x' => $plain->getTime('opens')->hour()])));
    }

    #[TestDox('What is no time of day is refused: by PHP where it is known, by the database where it is not')]
    public function testRefused(): void
    {
        $s = $this->shops ?? self::fail();
        [$opens, $closes, $at] = [$s->getTime('opens'), $s->getTime('closes'), $s->getDateTime('made')];

        foreach (['24:01', '10:60', '10', 'noon', '10:00+02', '-1:00', ''] as $bad) {
            try {
                $opens->less($bad);
                self::fail("Taken: $bad");
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString("A time of day is written '10:30'", $e->getMessage());
            }

            try {
                $this->one(Sql::value($bad)->to(Column::time()));
                self::fail("Cast: $bad");
            } catch (QueryException) {
            }
        }

        foreach ([
            "SELECT TIME '25:00' AS x" => 'A time of day is written',
            "SELECT opens + INTERVAL '1' MONTH AS x FROM {$s}" => 'has no months',
            'SELECT LOCALTIME AS x' => 'CURRENT_TIME',
            "SELECT CAST(TRUE AS time) AS x" => 'Boolean is not converted to time',
            "SELECT opens + 1 AS x FROM {$s}" => 'is moved by hours',
            "SELECT CAST(opens AS text FORMAT 'DD HH24') AS x FROM {$s}" => 'has no days',
        ] as $sql => $message) {
            try {
                $this->one($sql, false);
                self::fail("Read: $sql");
            } catch (SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        $this->expectExceptionMessage('A time of day is moved by hours, minutes and seconds.');
        $opens->plus(1, TimeUnit::Day);
    }

    #[TestDox('A table with times: its defaults, its checks, read back and made anew the same')]
    public function testTable(): void
    {
        $db = $this->db ?? self::fail();
        $t = new Table('t_times');
        $db->execute(new DropTable([$t], ifExists: true));
        $db->execute(Sql::statement("CREATE TABLE t_times (id integer NOT NULL, a time NOT NULL DEFAULT TIME '08:00', b time NULL DEFAULT CURRENT_TIME, d date NOT NULL DEFAULT DATE '2026-01-02', CHECK (a < TIME '20:00' AND a >= TIME '07:30'), CHECK (d > DATE '2020-01-02'))"));
        $db->execute(Sql::statement('INSERT INTO t_times (id) VALUES (1)'));
        $read = $db->schema()->table('t_times') ?? self::fail();
        self::assertSame([['a' => '08:00:00', 'b' => true]], $db->fetchAll((new Rows())->from($read)->select(['a' => $read->a, 'b' => $read->b->isNull()->not()])));

        try {
            $db->execute((new Rows())->insert($read, ['id' => 2, 'a' => '20:00']));
            self::fail('Later than the check lets.');
        } catch (QueryException) {
        }

        $made = $db->compile(new CreateTable($read))->sql;
        $db->execute(new DropTable([$t]));
        $db->execute(new CreateTable($read));
        self::assertSame($made, $db->compile(new CreateTable($db->schema()->table('t_times') ?? self::fail()))->sql);
        $db->execute(new DropTable([$t]));
    }

    private static function microsecond(): DateInterval
    {
        $interval = new DateInterval('PT0S');
        $interval->f = 0.000001;

        return $interval;
    }

    private function one(AbstractType|string $value, bool $ofRow = true): mixed
    {
        $db = $this->db ?? self::fail();
        $s = $this->shops ?? self::fail();
        $query = is_string($value)
            ? Sql::statement($ofRow ? "SELECT $value AS x FROM {$s} WHERE id = 1" : $value) // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
            : (new Rows())->from($s)->where($s->id->equals(1))->select(['x' => $value]);
        $x = $db->fetchValue($query);

        return $x instanceof DateInterval ? $x->format('%r%d %h:%i:%s.%F') : $x;
    }
}
