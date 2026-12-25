<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Ddl\RenameTable;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Range;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\ConstraintKind;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Type\NumericType;
use EugeneErg\Preparer\Type\RangeType;
use EugeneErg\Preparer\Type\StringType;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Tests\Connection;

/** UNIQUE (room, during WITHOUT OVERLAPS): PostgreSQL's EXCLUDE, MySQL's triggers and locks of ours (docs/ddl.md). */
abstract class OverlapsResultsTestCase extends TestCase
{
    private Connection $db;

    abstract protected static function dsn(): string;

    protected static function connect(): Connection
    {
        $dsn = getenv(static::dsn());

        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        return new Connection(new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
    }

    protected function setUp(): void
    {
        $this->db = static::connect();
        $this->db->execute(new DropTable([new Table('ov_bookings'), new Table('ov_renamed')], ifExists: true));

        if ($this->db->family() === 'postgres') {
            (new PDO((string) getenv(static::dsn())))->exec('CREATE EXTENSION IF NOT EXISTS btree_gist');
        }
    }

    protected function tearDown(): void
    {
        $this->db->execute(new DropTable([new Table('ov_bookings'), new Table('ov_renamed')], ifExists: true));
    }

    /** @return Table<array{id: Column<NumericType>, room: Column<StringType>, during: Column<RangeType<NumericType>>, off: Column<BooleanType>}> */
    private static function bookings(): Table
    {
        return new Table('ov_bookings', columns: [
            'id' => Column::integer()->primaryKey(),
            'room' => Column::varchar(20)->nullable(),
            'during' => Column::range(Column::integer())->nullable(),
            'off' => Column::boolean()->default(false),
        ]);
    }

    private function refused(Statement $statement, string $why): void
    {
        try {
            $this->db->execute($statement);
            self::fail('Not refused: ' . $why);
        } catch (QueryException $e) {
            self::assertStringContainsString('ov_bookings_room_during_excl', $e->getMessage(), $why);
        }
    }

    #[TestDox('Two rows of one room do not overlap: of an insert, of an update; what touches, other rooms, NULLs and empty ranges may')]
    public function testKept(): void
    {
        $bookings = self::bookings()->unique(['room'], withoutOverlaps: 'during');
        $this->db->execute(new CreateTable($bookings));
        $add = static fn (int $id, ?string $room, ?Range $during): Statement => (new Rows())->insert($bookings, ['id' => $id, 'room' => $room, 'during' => $during]);

        $this->db->execute($add(1, 'a', Range::of(10, 20)));
        $this->refused($add(2, 'a', Range::of(15, 25)), 'overlaps');
        $this->refused($add(2, 'a', Range::of(null, null)), 'endless');
        $this->db->execute($add(2, 'a', Range::of(20, 30)));
        $this->db->execute($add(3, 'A', Range::of(15, 25)));
        $this->db->execute($add(4, null, Range::of(10, 20)));
        $this->db->execute($add(5, null, Range::of(10, 20)));
        $this->db->execute($add(6, 'a', null));
        $this->db->execute($add(7, 'a', Range::empty()));
        $this->db->execute($add(8, 'a', Range::empty()));
        self::assertSame(8, $this->db->fetchValue(Sql::select("SELECT COUNT(*) AS n FROM {$bookings}")));

        $of = static fn (int $id, array $set): Statement => (new Rows())->from($bookings)->where($bookings->id->equals($id))->update($bookings, $set);
        $this->refused($of(3, ['room' => 'a']), 'moved to the room');
        $this->refused($of(2, ['during' => Range::of(19, 30)]), 'made longer');
        $this->db->execute($of(2, ['during' => Range::of(25, 30)]));
        $this->db->execute($of(1, ['during' => Range::of(10, 25)]));
        $this->db->execute($of(1, ['off' => true]));

        // of several rows none is written when one is refused
        $this->refused(Sql::statement("INSERT INTO {$bookings} (id, room, during) VALUES (10, 'b', int8range(1, 5)), (11, 'b', int8range(4, 6))"), 'of one insert');
        self::assertSame(8, $this->db->fetchValue(Sql::select("SELECT COUNT(*) AS n FROM {$bookings}")));
    }

    #[TestDox('Only of the rows a condition holds for: one cancelled does not count, taken back it does')]
    public function testSome(): void
    {
        $bookings = self::bookings();
        $bookings->unique(['room'], withoutOverlaps: 'during', where: $bookings->off->not());
        $this->db->execute(new CreateTable($bookings));
        $add = static fn (int $id, bool $off, Range $during): Statement => (new Rows())->insert($bookings, ['id' => $id, 'room' => 'a', 'during' => $during, 'off' => $off]);
        $this->db->execute($add(1, false, Range::of(10, 20)));
        $this->db->execute($add(2, false, Range::of(20, 30)));
        $this->db->execute($add(3, true, Range::of(10, 30)));
        $this->refused($add(4, false, Range::of(29, 31)), 'overlaps');
        $back = Sql::statement("UPDATE {$bookings} b SET off = false WHERE b.id = 3");
        $this->refused($back, 'taken back');
        $this->db->execute(Sql::statement("UPDATE {$bookings} b SET off = true WHERE b.id IN (1, 2)"));
        $this->db->execute($back);
    }

    #[TestDox('Read back with the schema, made anew by it, added to a table that is there, dropped by its name, renamed')]
    public function testSchema(): void
    {
        $bookings = self::bookings();
        $bookings->unique(['room'], withoutOverlaps: 'during', where: $bookings->off->not());
        $this->db->execute(new CreateTable($bookings));
        $read = $this->db->schema()->table('ov_bookings');
        self::assertNotNull($read);
        $made = array_values(array_filter($read->getConstraints(), static fn (Constraint $c): bool => $c->kind === ConstraintKind::Exclusion));
        self::assertCount(1, $made);
        self::assertSame([['room'], 'during', null], [$made[0]->columns, $made[0]->withoutOverlaps, $made[0]->name]);
        self::assertNotNull($made[0]->check);
        self::assertSame([['id']], $read->getKeys());
        self::assertSame([], $this->db->schema()->indexes('ov_bookings'));
        self::assertNotContains('preparer_locks', $this->db->schema()->tables());

        $this->db->execute(new DropTable([$bookings]));
        $this->db->execute(new CreateTable($read));
        $row = static fn (int $id, string $table = 'ov_bookings'): Statement => (new Rows())->insert(new Table($table, columns: self::bookings()->getColumns()), ['id' => $id, 'room' => 'a', 'during' => Range::of(1, 5)]);
        $this->db->execute($row(1));
        $this->refused($row(2), 'made of what was read');

        // by its name, of a table not described
        $this->db->execute(Sql::statement('ALTER TABLE ov_bookings DROP CONSTRAINT ov_bookings_room_during_excl'));
        $this->db->execute($row(2));
        $add = Sql::statement('ALTER TABLE ov_bookings ADD UNIQUE (room, during WITHOUT OVERLAPS)');
        $this->refused($add, 'rows that overlap already');
        $this->db->execute($row(3)); // and nothing is left of it
        $this->db->execute(Sql::statement('DELETE FROM ov_bookings b WHERE b.id > 1'));
        $this->db->execute($add);
        $this->refused($row(2), 'added');

        if ($this->db->family() === 'mysql') {
            foreach (['RENAME COLUMN during TO at', 'DROP COLUMN room'] as $change) {
                try {
                    $this->db->execute(Sql::statement("ALTER TABLE ov_bookings $change")); // @phpstan-ignore preparer.rawInterpolation (of the list above)
                    self::fail($change);
                } catch (PlacementException $e) {
                    self::assertStringContainsString('is of the constraint "ov_bookings_room_during_excl"', $e->getMessage());
                }
            }

            $this->db->execute(Sql::statement('ALTER TABLE ov_bookings DROP COLUMN off'));
            $this->db->execute(Sql::statement('ALTER TABLE ov_bookings ADD COLUMN off boolean NOT NULL DEFAULT false'));
        }

        $this->db->execute(new RenameTable(new Table('ov_bookings'), 'ov_renamed'));
        $this->refused($row(2, 'ov_renamed'), 'renamed');
        $this->db->execute((new Rows())->from($all = new Table('ov_renamed'))->delete($all));
        $this->db->execute($row(2, 'ov_renamed'));
    }

    #[TestDox('No two rows at all, of a range alone; and of dates')]
    public function testAlone(): void
    {
        $days = new Table('ov_bookings', columns: ['id' => Column::integer()->primaryKey(), 'days' => Column::range(Column::date())]);
        $days->unique([], withoutOverlaps: 'days');
        $this->db->execute(new CreateTable($days));
        $this->db->execute(Sql::statement("INSERT INTO {$days} (id, days) VALUES (1, daterange(CAST('2026-01-01' AS date), CAST('2026-01-05' AS date))), (2, daterange(CAST('2026-01-05' AS date), CAST('2026-01-07' AS date)))"));
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('ov_bookings_days_excl');
        $this->db->execute(Sql::statement("INSERT INTO {$days} (id, days) VALUES (3, daterange(CAST('2026-01-06' AS date), CAST('2026-02-01' AS date)))"));
    }

    #[TestDox('where: is of withoutOverlaps:, nullsEqual: is not')]
    public function testMistakes(): void
    {
        $bookings = self::bookings();

        foreach ([
            static fn (): Table => $bookings->unique(['room'], where: $bookings->off->not()),
            static fn (): Table => $bookings->unique(['room'], nullsEqual: true, withoutOverlaps: 'during'),
        ] as $made) {
            try {
                $made();
                self::fail('Not refused.');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('of it', str_replace('withoutOverlaps:', 'of it', $e->getMessage()));
            }
        }
    }
}
