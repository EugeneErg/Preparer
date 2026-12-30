<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Query\SelectQuery;
use DateTimeImmutable;
use DateTimeZone;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Enum\TimeUnit;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use EugeneErg\Preparer\Type\DateTimeType;
use EugeneErg\Preparer\Type\NumericType;
use EugeneErg\Preparer\Type\StringType;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Tests\Connection;

/** AT TIME ZONE and dates as text: the same in both, in a session of any zone (docs/functions.md). */
abstract class ZonesResultsTestCase extends TestCase
{
    private ?PDO $pdo = null;

    abstract protected static function connect(): ?PDO;

    /** The zone of the session. */
    abstract protected static function session(string $zone): string;

    protected function setUp(): void
    {
        $this->pdo = static::connect();

        if ($this->pdo === null) {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $db = $this->db();
        $db->execute(new DropTable([$this->events()], ifExists: true));
        $db->execute(new CreateTable($this->events()));

        foreach ([['2026-07-01T22:05:06.123456+00:00', '2026-07-01 12:05:06.123456', '+05:30'], ['2026-10-25T00:30:00+00:00', '2026-10-25 02:30:00', 'America/New_York'], ['2026-10-25T01:30:00+00:00', '2026-03-29 02:30:00', 'UTC']] as $i => [$moment, $local, $zone]) {
            $db->execute((new Rows())->insert($this->events(), ['id' => $i + 1, 'at' => new DateTimeImmutable($moment), 'local' => new DateTimeImmutable($local), 'zone' => $zone]));
        }
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null) {
            $this->db()->execute(new DropTable([$this->events()], ifExists: true));
        }
    }

    #[TestDox('A PHP date as a parameter: the moment beside a column of moments, its own clock beside a time without a zone, the day beside a day')]
    public function testParameter(): void
    {
        $t = new Table('z_dates', columns: ['id' => Column::integer()->primaryKey(), 'at' => Column::timestampTz(), 'local' => Column::timestamp(), 'day' => Column::date()]);
        $db = $this->db();
        $this->pdo?->exec(static::session('-08:00'));
        $db->execute(new DropTable([$t], ifExists: true));
        $db->execute(new CreateTable($t));
        $date = new DateTimeImmutable('2026-01-01 01:30:00.5+05:00');

        try {
            $db->execute(Sql::statement("INSERT INTO {$t} (id, at, local, day) VALUES (1, :date, :date, :date)"), ['date' => $date]);

            foreach (['at' => $t->at, 'local' => $t->local, 'day' => $t->day] as $column => $of) {
                $rows = fn (BooleanType $where): SelectQuery => (new Rows())->from($t)->where($where)->select(['id' => $t->id]);

                foreach ([
                    'a value' => [$rows($of->equals($date)), []],
                    'a parameter' => [$rows($of->equals(Sql::param('date'))), ['date' => $date]],
                    'in a string' => [$rows(Sql::condition("{$of} = :date")), ['date' => $date]],
                    'in a string, at once' => [$rows(Sql::condition("{$of} = :date", ['date' => $date])), []],
                    'in a list' => [$rows(Sql::condition("{$of} IN (:dates)")), ['dates' => [$date]]],
                    'of another zone' => [$rows($of->equals(Sql::param('date'))), ['date' => $column === 'at' ? $date->setTimezone(new DateTimeZone('-03:00')) : $date]],
                ] as $how => [$query, $bind]) {
                    self::assertSame([['id' => 1]], $db->fetchAll($query, $bind), "$column: $how");
                }
            }
        } finally {
            $db->execute(new DropTable([$t]));
        }
    }

    #[TestDox('A PHP date chosen by CASE or COALESCE is the moment it is, beside a column of moments and written into one')]
    public function testChosen(): void
    {
        $e = $this->events();
        $date = new DateTimeImmutable('2026-01-01 12:00:00+05:00');
        $db = $this->db();
        $this->pdo?->exec(static::session('UTC'));

        foreach ([Sql::case()->when($e->id->equals(1), $date)->else($date), Sql::value($date)->coalesce($date)] as $chosen) {
            $db->execute((new Rows())->from($e)->where($e->id->equals(1))->update($e, ['at' => $chosen]));
            $one = (new Rows())->from($e)->where($e->id->equals(1))->where($e->at->equals($chosen));
            $found = $db->fetchOne($one->select(['at' => $e->at, 'same' => Sql::case()->when($e->id->equals(5), $e->at)->else($date)]));
            self::assertEquals(['at' => $date, 'same' => $date], $found);
        }
    }

    #[TestDox('A moment is the time on the clocks there, whatever the session; a time there is the moment')]
    public function testZones(): void
    {
        $e = $this->events();
        $text = static fn (DateTimeType $at): StringType => $at->format('Y-m-d H:i:s');

        foreach (['UTC', 'Europe/Berlin', '-08:00'] as $session) {
            $this->pdo?->exec(static::session($session));

            foreach ([
                1 => [
                    [$e->at->atTimeZone('Europe/Moscow'), "e.at AT TIME ZONE 'Europe/Moscow'", '2026-07-02 01:05:06'],
                    [$e->at->atTimeZone('+03:00'), "e.at AT TIME ZONE '+03:00'", '2026-07-02 01:05:06'],
                    [$e->at->atTimeZone(new DateTimeZone('-03:30')), "e.at AT TIME ZONE INTERVAL '-3:30' HOUR TO MINUTE", '2026-07-01 18:35:06'],
                    [$e->at->atTimeZone($e->zone), 'e.at AT TIME ZONE e.zone', '2026-07-02 03:35:06'],
                    [$e->at->atTimeZone('Europe/Moscow')->truncate(TimeUnit::Day), "date_trunc('day', e.at AT TIME ZONE 'Europe/Moscow')", '2026-07-02 00:00:00'],
                    [$e->local->atTimeZone('Europe/Berlin')->atTimeZone('UTC'), "e.local AT TIME ZONE 'Europe/Berlin' AT TIME ZONE 'UTC'", '2026-07-01 10:05:06'],
                    [$e->local->atTimeZone($e->zone)->atTimeZone('UTC'), "e.local AT TIME ZONE e.zone AT TIME ZONE 'UTC'", '2026-07-01 06:35:06'],
                ],
                // the hour the clocks go through twice: of a time in it the second
                2 => [
                    [$e->at->atTimeZone('Europe/Berlin'), "e.at AT TIME ZONE 'Europe/Berlin'", '2026-10-25 02:30:00'],
                    [$e->at->atTimeZone('UTC'), "e.at AT TIME ZONE 'UTC'", '2026-10-25 00:30:00'],
                ],
                3 => [[$e->at->atTimeZone('UTC'), "e.at AT TIME ZONE 'UTC'", '2026-10-25 01:30:00']],
            ] as $id => $cases) {
                foreach ($cases as [$object, $string, $expected]) {
                    self::assertSame($expected, $this->db()->fetchValue(new SelectQuery(['a' => $text($object)], (new Rows())->from($e)->where($e->id->equals($id)))), "$session: $string");
                    self::assertSame($expected, $this->db()->fetchValue(Sql::select("SELECT CAST($string AS text FORMAT 'YYYY-MM-DD HH24:MI:SS') AS a FROM {$e} e WHERE e.id = $id")), "$session: $string"); // @phpstan-ignore preparer.rawInterpolation, preparer.rawInterpolation (the strings are here)
                }
            }

            // compared as moments, grouped by days there
            self::assertSame([['id' => 2]], $this->db()->fetchAll(Sql::select("SELECT e.id FROM {$e} e WHERE e.local AT TIME ZONE '+02:00' = e.at")));
            self::assertSame([['n' => 1], ['n' => 2]], $this->db()->fetchAll(Sql::select("SELECT count(*) AS n FROM {$e} e GROUP BY date_trunc('day', e.at AT TIME ZONE 'Europe/Moscow') ORDER BY date_trunc('day', e.at AT TIME ZONE 'Europe/Moscow')")));
        }

        $this->pdo?->exec(static::session('UTC'));
        self::assertSame('2026-10-25 01:30:00', $this->db()->fetchValue(Sql::select("SELECT CAST(e.local AT TIME ZONE 'Europe/Berlin' AT TIME ZONE 'UTC' AS text) AS a FROM {$e} e WHERE e.id = 2")));
    }

    #[TestDox('Refused: a time the clocks jump over, a zone there is not, a value that may be either')]
    public function testRefused(): void
    {
        $e = $this->events();

        try {
            $this->db()->fetchAll(Sql::select("SELECT e.local AT TIME ZONE 'Europe/Berlin' AS a FROM {$e} e WHERE e.id = 3"));
            self::fail('There was no such time.');
        } catch (QueryException $x) {
            self::assertStringContainsString('no such time in the zone', $x->getMessage());
        }

        try {
            $this->db()->fetchAll(new SelectQuery(['a' => $e->at->atTimeZone($e->zone->replace('UTC', 'No/Where'))], (new Rows())->from($e)));
            self::fail('There is no such zone.');
        } catch (QueryException $x) {
            self::assertStringContainsString('time zone', $x->getMessage());
        }

        foreach (['MSK', '+3', '+25:00'] as $zone) {
            try {
                $e->at->atTimeZone($zone);
                self::fail($zone);
            } catch (\InvalidArgumentException $x) {
                self::assertStringContainsString('There is no time zone', $x->getMessage());
            }
        }

        foreach (["TO_CHAR(e.at, 'YYYY')" => 'FORMAT', "CONVERT_TZ(e.at, 'UTC', 'UTC')" => 'AT TIME ZONE', "e.id AT TIME ZONE 'UTC'" => 'of a date and time', "CAST(e.at AS text FORMAT 'Month')" => '"Month" is not there', "CAST(e.id AS text FORMAT 'YYYY')" => 'of a date'] as $string => $message) {
            try {
                Sql::select("SELECT $string AS a FROM {$e} e"); // @phpstan-ignore preparer.rawInterpolation (the strings are here)
                self::fail($string);
            } catch (SyntaxException $x) {
                self::assertStringContainsString($message, $x->getMessage());
            }
        }

        $this->expectException(PlacementException::class);
        $this->expectExceptionMessage('whether it is a moment or a time on some clock');
        (new Table('events'))->getDateTime('at')->atTimeZone('UTC');
    }

    #[TestDox('A date as text by the letters of PHP, and of the standard in a string')]
    public function testFormat(): void
    {
        $e = $this->events();
        $local = new DateTimeImmutable('2026-07-01 12:05:06.123456');

        foreach (['d.m.Y H:i', 'j/n/y g:i A', 'H\hi \"100%\" \'\\\\', 's.v u v', 'o-W', 'G', 'Y г.'] as $format) {
            self::assertSame($local->format($format), $this->db()->fetchValue(new SelectQuery(['a' => $e->local->format($format)], (new Rows())->from($e)->where($e->id->equals(1)))), $format);
        }

        self::assertSame("01.07.2026 12:05 at 1's \"", $this->db()->fetchValue(Sql::select("SELECT CAST(e.local AS text FORMAT 'DD.MM.YYYY HH24:MI \"at\" FMDD''\"s\" ') AS a FROM {$e} e WHERE e.id = 1")) . '"');

        foreach (['D', 'M', 'e', ''] as $format) {
            try {
                $e->local->format($format);
                self::fail($format);
            } catch (\InvalidArgumentException) {
            }
        }
    }

    /** @return Table<array{id: Column<NumericType>, at: Column<DateTimeType>, local: Column<DateTimeType>, zone: Column<StringType>}> */
    private function events(): Table
    {
        return new Table('zone_events', columns: ['id' => Column::integer(), 'at' => Column::timestampTz(), 'local' => Column::timestamp(), 'zone' => Column::varchar(40)]);
    }

    private function db(): Connection
    {
        return new Connection($this->pdo ?? throw new \LogicException('No connection.'));
    }
}
