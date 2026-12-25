<?php

declare(strict_types=1);

namespace Tests\Integration;

use DateTimeImmutable;
use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Range;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\Partition;
use EugeneErg\Preparer\Schema\PartitionKind;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Type\DateTimeType;
use EugeneErg\Preparer\Type\NumericType;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Tests\Connection;

/** Tables in partitions (docs/partitions.md): made, read back, added to, taken from — the same in both databases. */
abstract class PartitionsResultsTestCase extends TestCase
{
    private Connection $db;

    abstract protected static function dsn(): string;

    protected function setUp(): void
    {
        $dsn = getenv(static::dsn());

        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $this->db = new Connection(new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        $this->clean();
    }

    protected function tearDown(): void
    {
        $this->clean();
    }

    private function clean(): void
    {
        $this->db->execute(new DropTable([new Table('pt_events'), new Table('pt_events_y2025'), new Table('pt_users')], ifExists: true));
    }

    /** @return Table<array{id: Column<NumericType>, at: Column<DateTimeType>, n: Column<NumericType>}> */
    private static function events(): Table
    {
        return new Table('pt_events', columns: [
            'id' => Column::bigInt()->identity()->primaryKey(),
            'at' => Column::timestamp()->primaryKey(),
            'n' => Column::integer()->default(0),
        ]);
    }

    private function refused(Statement $statement, string $why): void
    {
        try {
            $this->db->execute($statement);
            self::fail('Not refused: ' . $why);
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    /** @param Table<array{id: Column<NumericType>, at: Column<DateTimeType>, n: Column<NumericType>}> $events */
    private function add(Table $events, string $at): Statement
    {
        return (new Rows())->insert($events, ['at' => new DateTimeImmutable($at)]);
    }

    #[TestDox('By a range: rows lie each in its own, those of none are refused; added, dropped with its rows, detached to a table')]
    public function testRange(): void
    {
        $events = self::events()->partitionByRange('at', [
            'y2024' => Range::of('2024-01-01', '2025-01-01'),
            'y2025' => Range::of(new DateTimeImmutable('2025-01-01'), new DateTimeImmutable('2026-01-01')),
        ]);

        $this->db->execute(new CreateTable($events));
        $this->db->execute($this->add($events, '2024-05-05'));
        $this->db->execute($this->add($events, '2025-01-01'));
        $this->db->execute($this->add($events, '2025-12-31 23:59:59'));
        $this->refused($this->add($events, '2023-12-31'), 'before the first');
        $this->refused($this->add($events, '2026-01-01'), 'after the last');
        $count = fn (string $table = 'pt_events'): int => count($this->db->fetchAll((new Rows())->from($t = new Table($table, columns: self::events()->getColumns()))->select(['id' => $t->id])));
        self::assertSame(3, $count());
        self::assertNotContains('pt_events_y2025', $this->db->schema()->tables());

        // of a table not described
        $this->db->execute(new AlterTable(new Table('pt_events'), partitions: ['y2026' => Range::of(new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2027-01-01'))]));
        $this->db->execute($this->add($events, '2026-01-01'));
        $this->db->execute(Sql::statement('ALTER TABLE pt_events DROP PARTITION y2024'));
        self::assertSame(3, $count());

        $this->db->execute(new AlterTable($events, partitions: ['y2025' => Partition::detach()]));
        self::assertSame([1, 2], [$count(), $count('pt_events_y2025')]);
        self::assertContains('pt_events_y2025', $this->db->schema()->tables());
        self::assertNull($this->db->schema()->table('pt_events_y2025')?->getPartitioning());

        if ($this->db->family() === 'mysql') {
            $this->expectException(PlacementException::class);
            $this->expectExceptionMessage('right after the last one only');
        }

        $this->db->execute(new AlterTable($events, partitions: ['y2030' => Range::of('2030-01-01', null)]));
        $this->db->execute($this->add($events, '2050-01-01'));
    }

    #[TestDox('Read back with the schema and made anew by it')]
    public function testRead(): void
    {
        $this->db->execute(Sql::statement("CREATE TABLE pt_events (id bigint NOT NULL, at date NOT NULL, PRIMARY KEY (id, at))
            PARTITION BY RANGE (at) (PARTITION old FOR VALUES FROM (MINVALUE) TO ('2025-01-01'), PARTITION new FOR VALUES FROM ('2025-01-01') TO (MAXVALUE))"));
        $read = $this->db->schema()->table('pt_events');
        $partitioning = $read?->getPartitioning();
        self::assertNotNull($read);
        self::assertNotNull($partitioning);
        self::assertSame([PartitionKind::Range, 'at', ['old', 'new']], [$partitioning->kind, $partitioning->column, array_keys($partitioning->parts)]);
        self::assertEquals(['old' => Range::of(null, '2025-01-01'), 'new' => Range::of('2025-01-01', null)], $partitioning->parts);
        $this->db->execute(new DropTable([$read]));
        $this->db->execute(new CreateTable($read));
        self::assertEquals($partitioning, $this->db->schema()->table('pt_events')?->getPartitioning());
    }

    #[TestDox('By a list, by whole numbers, by a hash')]
    public function testOthers(): void
    {
        $users = new Table('pt_users', columns: ['id' => Column::integer(), 'country' => Column::varchar(5)->nullable()]);
        $users->partitionByList('country', ['cis' => ['ru', "b'y"], 'none' => [null]]);
        $this->db->execute(new CreateTable($users));
        $add = static fn (?string $country): Statement => (new Rows())->insert($users, ['id' => 1, 'country' => $country]);
        $this->db->execute($add('ru'));
        $this->db->execute($add(null));
        $this->refused($add('us'), 'of no list');
        self::assertEquals(['cis' => ['ru', "b'y"], 'none' => [null]], $this->db->schema()->table('pt_users')?->getPartitioning()->parts ?? []);
        $this->db->execute(Sql::statement("ALTER TABLE pt_users ADD PARTITION us FOR VALUES IN ('us'), DROP PARTITION cis"));
        $this->db->execute($add('us'));
        $this->refused($add('ru'), 'dropped');
        $this->db->execute(new DropTable([$users]));

        $numbers = new Table('pt_users', columns: ['id' => Column::integer()->nullable()]);
        $numbers->partitionByRange('id', ['a' => Range::of(0, 10), 'b' => Range::of(10, 20)]);
        $this->db->execute(new CreateTable($numbers));
        $this->db->execute((new Rows())->insert($numbers, ['id' => 0]));
        $this->refused((new Rows())->insert($numbers, ['id' => null]), 'NULL is in no range');
        $this->refused((new Rows())->insert($numbers, ['id' => -1]), 'before the first');
        self::assertEquals(Range::of(10, 20), $this->db->schema()->table('pt_users')?->getPartitioning()->parts['b'] ?? null);
        $this->db->execute(new DropTable([$numbers]));

        $even = new Table('pt_users', columns: ['id' => Column::uuid()->primaryKey()]);
        $even->partitionByHash('id', 3);
        $this->db->execute(new CreateTable($even));
        $this->db->execute(Sql::statement("INSERT INTO {$even} (id) VALUES (gen_random_uuid()), (gen_random_uuid())"));
        self::assertSame(3, $this->db->schema()->table('pt_users')?->getPartitioning()?->count);
        self::assertSame(['pt_users'], array_values(preg_grep('/^pt_/', $this->db->schema()->tables()) ?: []));
    }

    #[TestDox('A key without the column of the partitions, and other mistakes, are told before the query')]
    public function testMistakes(): void
    {
        $events = new Table('pt_events', columns: ['id' => Column::integer()->primaryKey(), 'at' => Column::date()]);

        foreach ([
            'keep a key inside a partition only' => fn () => $this->db->execute(new CreateTable($events->partitionByRange('at', ['a' => Range::of(null, null)]))),
            'without the upper one' => static fn () => $events->partitionByRange('at', ['a' => Range::of(1, 5, \EugeneErg\Preparer\Enum\Bounds::Closed)]),
            'it is the values' => static fn () => $events->partitionByList('id', ['a' => Range::of(1, 5)]), // @phpstan-ignore argument.type (a mistake)
            'are of AlterTable' => static fn () => $events->partitionByRange('at', ['a' => Partition::drop()]),
        ] as $message => $made) {
            try {
                $made();
                self::fail($message);
            } catch (InvalidArgumentException|PlacementException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        if ($this->db->family() === 'mysql') {
            $gap = new Table('pt_events', columns: ['at' => Column::integer()]);
            $gap->partitionByRange('at', ['a' => Range::of(0, 5), 'b' => Range::of(7, 9)]);
            $this->expectException(PlacementException::class);
            $this->expectExceptionMessage('without gaps');
            $this->db->execute(new CreateTable($gap));
        }
    }
}
