<?php

declare(strict_types=1);

namespace Tests\Integration;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Tests\Connection;

/** Dates made of numbers and texts, and cut into periods, are the same in both databases (docs/functions.md). */
abstract class DatesResultsTestCase extends TestCase
{
    private ?Connection $db = null;

    private ?PDO $pdo = null;

    abstract protected static function dsn(): string;

    protected function setUp(): void
    {
        $dsn = getenv(static::dsn());

        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $this->pdo = new PDO($dsn);
        $this->db = new Connection($this->pdo);
        $t = self::table();
        $this->db->execute(new DropTable([$t], ifExists: true));
        $this->db->execute(new CreateTable($t));
        $this->db->execute((new Rows())->insert($t, ['id' => 1, 's' => '25.12.2026', 'n' => 2, 'at' => new DateTimeImmutable('2026-02-10 10:38:20.5'), 'tz' => new DateTimeImmutable('2026-10-25 01:40:00+00:00')]));
    }

    protected function tearDown(): void
    {
        $this->db?->execute(new DropTable([self::table()], ifExists: true));
    }

    #[DataProvider('values')]
    #[TestDox('$value')]
    public function testValue(string $value, ?string $expected): void
    {
        $t = self::table();
        self::assertSame($expected, self::text($this->db()->fetchValue(Sql::select("SELECT $value AS v FROM {$t} t")))); // @phpstan-ignore preparer.rawInterpolation (the test passes strings through)
    }

    /** @return iterable<array{string, string|null}> */
    public static function values(): iterable
    {
        yield ['MAKE_DATE(2026, t.n, 28)', '2026-02-28 00:00:00.000000'];
        yield ['MAKE_DATE(26, 1, 2)', '0026-01-02 00:00:00.000000'];
        yield ['MAKE_DATE(2024, t.n, 29)', '2024-02-29 00:00:00.000000'];
        yield ['MAKE_DATE(2026, NULLIF(t.n, 2), 1)', null];
        yield ["MAKE_DATE(2026, 1, 31) + INTERVAL '1' DAY", '2026-02-01 00:00:00.000000'];
        yield ['MAKE_TIMESTAMP(2026, 2, 28, 9, 30, 1.5)', '2026-02-28 09:30:01.500000'];
        yield ['MAKE_TIMESTAMP(2026, 12, 31, 23, 59, 60)', '2027-01-01 00:00:00.000000'];
        yield ["CAST(t.s AS date FORMAT 'DD.MM.YYYY')", '2026-12-25 00:00:00.000000'];
        yield ["CAST('5/1/26 9:05 pm' AS timestamp FORMAT 'FMDD/FMMM/YY FMHH12:MI AM')", '2026-01-05 21:05:00.000000'];
        yield ["CAST('12:05 AM 05.01.70' AS timestamp FORMAT 'HH12:MI AM DD.MM.YY')", '1970-01-05 00:05:00.000000'];
        yield ["CAST('20261225T102030.123' AS timestamp FORMAT 'YYYYMMDD\"T\"HH24MISS.FF3')", '2026-12-25 10:20:30.123000'];
        yield ["CAST('12\\2026 [a]' AS date FORMAT 'MM\\YYYY [\"a\"]')", '2026-12-01 00:00:00.000000'];
        yield ["CAST(t.none AS date FORMAT 'DD.MM.YYYY')", null];
        yield ['TO_TIMESTAMP(1766700000)', '2025-12-25 22:00:00.000000'];
        yield ['TO_TIMESTAMP(t.n + 0.25)', '1970-01-01 00:00:02.250000'];
        yield ['EXTRACT(EPOCH FROM TO_TIMESTAMP(1766700000))', '1766700000'];
        yield ['LAST_DAY(t.at)', '2026-02-28 00:00:00.000000'];
        yield ["LAST_DAY(DATE '2024-02-29')", '2024-02-29 00:00:00.000000'];
        yield ["DATE_BIN(INTERVAL '15' MINUTE, t.at, TIMESTAMP '2001-01-01 00:00:00')", '2026-02-10 10:30:00.000000'];
        yield ["DATE_BIN(INTERVAL '15' MINUTE, t.at, TIMESTAMP '2030-01-01 00:05:00')", '2026-02-10 10:35:00.000000'];
        yield ["DATE_BIN(INTERVAL '7' DAY, t.at, TIMESTAMP '2001-01-01 00:00:00')", '2026-02-09 00:00:00.000000'];
        yield ["LOCALTIMESTAMP > TIMESTAMP '2026-01-01 00:00:00'", '1'];
    }

    #[TestDox('By objects, as PHP counts them')]
    public function testObjects(): void
    {
        $t = self::table();
        $row = $this->db()->fetchOne((new Rows())->from($t)->select([
            'date' => Sql::makeDate($t->at->year(), $t->at->month(), 1),
            'time' => Sql::makeTimestamp(2026, 12, 31, 1, 2, 3.25),
            'read' => $t->s->toDateTime('d.m.Y'),
            'zoned' => $t->s->toDateTime('d.m.Y')->plus(12, \EugeneErg\Preparer\Enum\TimeUnit::Hour)->atTimeZone('+03:00'),
            'moment' => $t->n->times(500_000_000)->toTimestamp(),
            'last' => $t->at->lastDay(),
            'bin' => $t->at->dateBin(new DateInterval('PT1H')),
            'week' => $t->at->dateBin(new DateInterval('P7D')),
            'from' => $t->at->dateBin(new DateInterval('PT20M'), new DateTimeImmutable('2026-01-01 00:05:00')),
            'now' => Sql::localTimestamp()->since($t->at)->greater(new DateInterval('P1D')),
        ]));
        self::assertSame([
            'date' => '2026-02-01 00:00:00.000000', 'time' => '2026-12-31 01:02:03.250000', 'read' => '2026-12-25 00:00:00.000000', 'zoned' => '2026-12-25 09:00:00.000000',
            'moment' => '2001-09-09 01:46:40.000000', 'last' => '2026-02-28 00:00:00.000000', 'bin' => '2026-02-10 10:00:00.000000', 'week' => '2026-02-09 00:00:00.000000',
            'from' => '2026-02-10 10:25:00.000000', 'now' => '1',
        ], array_map(self::text(...), $row ?? []));
    }

    #[TestDox('Any text is read as DateTime reads it, or fails; what format() has written is read back')]
    public function testReadAsPhp(): void
    {
        $t = self::table();
        mt_srand(11);

        foreach (['d.m.Y', 'j/n/y G:i', 'Y-m-d H:i:s', 'Ymd\THis', 'h:i A, d-m-Y', 'm.Y'] as $format) {
            for ($i = 0; $i < 12; ++$i) {
                $text = (new DateTimeImmutable('@' . mt_rand(0, 2_000_000_000)))->format($format);
                $wrong = $i % 3 === 0;

                if ($wrong) {
                    $at = mt_rand(0, strlen($text) - 1);
                    $text = substr($text, 0, $at) . ['9', 'x', '', '.', "\n"][mt_rand(0, 4)] . substr($text, $at + 1);
                }

                $date = DateTimeImmutable::createFromFormat("!$format", $text);
                $expected = $date === false || DateTimeImmutable::getLastErrors() !== false || strlen($text) !== strlen($date->format($format)) ? 'fails' : $date->format('Y-m-d H:i:s.u');
                $this->db()->execute((new Rows())->from($t)->update($t, ['s' => $text]));

                try {
                    $read = self::text($this->db()->fetchValue((new Rows())->from($t)->select(['v' => $t->s->toDateTime($format)])));
                } catch (QueryException) {
                    $read = 'fails';
                }

                self::assertSame($expected, $read, "$format of $text");
            }
        }
    }

    #[TestDox('Periods of a moment are of time passed, whatever the clocks of the session do')]
    public function testMoments(): void
    {
        $t = self::table();
        $mysql = $this->db()->family() === 'mysql';

        foreach (['+00:00', 'Europe/Berlin'] as $zone) {
            $this->pdo?->exec($mysql ? "SET time_zone = '$zone'" : "SET TIME ZONE '" . ($zone === '+00:00' ? 'UTC' : $zone) . "'");
            // the clocks of Berlin go back at 01:00 UTC
            $at = new DateTimeImmutable('2026-10-25 01:40:00+00:00');
            $this->db()->execute((new Rows())->from($t)->update($t, ['tz' => $at]));
            $row = $this->db()->fetchOne((new Rows())->from($t)->select([
                'bin' => $t->tz->dateBin(new DateInterval('PT4H'), new DateTimeImmutable('2026-01-01 23:00:00+00:00'))->equals(new DateTimeImmutable('2026-10-24 23:00:00+00:00')),
                'met' => $t->tz->dateBin(new DateInterval('PT30M'))->equals(new DateTimeImmutable('2026-10-25 03:30:00+02:00')),
                'made' => Sql::value(1_792_890_000)->toTimestamp()->equals($t->tz->dateBin(new DateInterval('PT1H'))),
            ])) ?? [];
            self::assertTrue($row['bin'], $zone);
            self::assertTrue($row['met'], $zone);
            self::assertTrue($row['made'], $zone);
        }
    }

    #[DataProvider('wrong')]
    #[TestDox('The database fails: $value')]
    public function testWrong(string $value): void
    {
        $t = self::table();
        $query = Sql::select("SELECT $value AS v FROM {$t} t"); // @phpstan-ignore preparer.rawInterpolation (the test passes strings through)
        $this->expectException(QueryException::class);
        $this->db()->fetchValue($query);
    }

    /** @return iterable<array{string}> */
    public static function wrong(): iterable
    {
        yield ['MAKE_DATE(2026, t.n, 30)'];
        yield ['MAKE_DATE(2026, 13, 1)'];
        yield ['MAKE_DATE(0, 1, 1)'];
        yield ['MAKE_TIMESTAMP(2026, 1, 1, 25, 0, 0)'];
        yield ['MAKE_TIMESTAMP(2026, 1, 1, 0, 60, 0)'];
        yield ["CAST('31.02.2026' AS date FORMAT 'DD.MM.YYYY')"];
        yield ["CAST('25/12-2026xx' AS date FORMAT 'DD.MM.YYYY')"];
        yield ["CAST(t.s AS date FORMAT 'YYYY-MM-DD')"];
        yield ["CAST('1.1.2026' AS date FORMAT 'DD.MM.YYYY')"];
    }

    #[DataProvider('refused')]
    #[TestDox('Refused when it is read: $value')]
    public function testRefused(string $value, string $message): void
    {
        $this->expectException(SyntaxException::class);
        $this->expectExceptionMessage($message);
        Sql::select("SELECT $value AS v FROM dates_rows t"); // @phpstan-ignore preparer.rawInterpolation (the test passes strings through)
    }

    /** @return iterable<array{string, string}> */
    public static function refused(): iterable
    {
        yield ["TO_DATE(t.s, 'DD.MM.YYYY')", 'Write CAST(x AS date FORMAT'];
        yield ["TO_TIMESTAMP(t.s, 'DD.MM.YYYY')", 'Write CAST(x AS timestamp FORMAT'];
        yield ['FROM_UNIXTIME(5)', 'Write TO_TIMESTAMP(n)'];
        yield ["CAST(t.s AS date FORMAT 'DD.MM')", 'it has no year'];
        yield ["CAST(t.s AS date FORMAT 'DD.YYYY')", 'a day goes with its month'];
        yield ["CAST(t.s AS date FORMAT 'IYYY-IW')", 'the number of its week'];
        yield ["CAST(t.s AS date FORMAT 'DD.MM.YYYY HH24:MI')", 'A date has no hours'];
        yield ["CAST(t.s AS timestamp FORMAT 'DD.MM.YYYY HH12:MI')", 'goes with AM or PM'];
        yield ["CAST(t.s AS date FORMAT 'DD.MM.YYYY.DD')", 'stands in it once'];
        yield ["DATE_BIN(INTERVAL '1' MONTH, t.at, TIMESTAMP '2001-01-01 00:00:00')", 'an interval of days, hours'];
    }

    #[TestDox('A period of months or of nothing is refused by objects')]
    public function testPeriods(): void
    {
        foreach (['P1M', 'PT0S'] as $length) {
            try {
                self::table()->at->dateBin(new DateInterval($length));
                self::fail('Not refused.');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('A period of dateBin()', $e->getMessage());
            }
        }
    }

    private static function text(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s.u'),
            is_scalar($value) => (string) $value,
            default => self::fail('Neither a date nor a number.'),
        };
    }

    private function db(): Connection
    {
        return $this->db ?? self::fail('No database.');
    }

    /**
     * @return Table<array{id: Column<\EugeneErg\Preparer\Type\NumericType>, s: Column<\EugeneErg\Preparer\Type\StringType>, n: Column<\EugeneErg\Preparer\Type\NumericType>,
     *     none: Column<\EugeneErg\Preparer\Type\StringType>, at: Column<\EugeneErg\Preparer\Type\DateTimeType>, tz: Column<\EugeneErg\Preparer\Type\DateTimeType>}>
     */
    private static function table(): Table
    {
        static $table = null;

        return $table ??= new Table('dates_rows', columns: [
            'id' => Column::integer()->primaryKey(),
            's' => Column::text(),
            'n' => Column::integer(),
            'none' => Column::text()->nullable(),
            'at' => Column::timestamp(),
            'tz' => Column::timestampTz(),
        ]);
    }
}
