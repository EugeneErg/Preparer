<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Ddl\CreateSequence;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropSequence;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Ddl\RestartSequence;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\Sequence;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Type\NumericType;
use EugeneErg\Preparer\Type\StringType;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Tests\Connection;

/** Numbers given out by the database (docs/sequences.md), the same from PostgreSQL's sequence and from MySQL's table and function. */
abstract class SequencesResultsTestCase extends TestCase
{
    private Connection $db;

    /** @var Table<array{id: Column<NumericType>, number: Column<NumericType>, name: Column<StringType>}> */
    private Table $invoices;

    abstract protected static function dsn(): string;

    protected static function connect(): Connection
    {
        $dsn = getenv(static::dsn());

        if ($dsn === false || $dsn === '') {
            self::markTestSkipped(static::dsn() . ' is not set.');
        }

        return new Connection(new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
    }

    protected function setUp(): void
    {
        $this->db = static::connect();
        $this->invoices = new Table('sq_invoices', columns: [
            'id' => Column::bigInt()->identity()->primaryKey(),
            'number' => Column::bigInt()->unique(),
            'name' => Column::varchar(20)->nullable(),
        ]);
        $this->db->execute(new DropTable([$this->invoices], ifExists: true));

        foreach (['sq_numbers', 'sq_down', 'sq_zero'] as $name) {
            $this->db->execute(new DropSequence(new Sequence($name), ifExists: true));
        }

        $this->db->execute(new CreateTable($this->invoices));
    }

    protected function tearDown(): void
    {
        $this->db->execute(new DropTable([$this->invoices], ifExists: true));
        $this->db->execute(new DropSequence(new Sequence('sq_numbers'), ifExists: true));
    }

    /** @return list<mixed> */
    private function numbers(): array
    {
        return array_column($this->db->fetchAll(Sql::select("SELECT i.number AS n FROM {$this->invoices} i ORDER BY i.id")), 'n');
    }

    private function next(Sequence $sequence): mixed
    {
        return $this->db->fetchValue(new SelectQuery(['n' => $sequence->next()]));
    }

    #[TestDox('One number for each row, of an insert, of a select, of an update')]
    public function testRows(): void
    {
        $numbers = new Sequence('sq_numbers', start: 100, step: 5);
        $this->db->execute(new CreateSequence($numbers));

        $this->db->execute((new Rows())->insert($this->invoices, ['number' => $numbers->next()]));
        $this->db->execute(Sql::statement("INSERT INTO {$this->invoices} (number) VALUES (NEXT VALUE FOR sq_numbers), (NEXT VALUE FOR {$numbers})"));
        self::assertSame([100, 105, 110], $this->numbers());

        $this->db->execute(Sql::statement("INSERT INTO {$this->invoices} (number) SELECT NEXT VALUE FOR {$numbers} AS number FROM {$this->invoices} i"));
        $all = $this->numbers();
        sort($all);
        self::assertSame([100, 105, 110, 115, 120, 125], $all);

        $this->db->execute(Sql::statement("UPDATE {$this->invoices} i SET number = NEXT VALUE FOR {$numbers} WHERE i.number < 110"));
        $all = $this->numbers();
        sort($all);
        self::assertSame([110, 115, 120, 125, 130, 135], $all);
    }

    #[TestDox('Computed from: one number for one call, or a refusal')]
    public function testComputed(): void
    {
        $this->db->execute(new CreateSequence($numbers = new Sequence('sq_numbers')));
        self::assertSame('INV-000001', $this->db->fetchValue(Sql::select("SELECT CONCAT('INV-', LPAD(CAST(NEXT VALUE FOR {$numbers} AS text), 6, '0')) AS n")));
        self::assertEquals(3, $this->db->fetchValue(Sql::select("SELECT MOD(MOD(NEXT VALUE FOR {$numbers}, 10) + 1, 5) AS n")));
        self::assertSame(3, $this->next($numbers));

        if ($this->db->family() === 'mysql') {
            $this->expectException(PlacementException::class);
            $this->expectExceptionMessage('take the number first');
        }

        self::assertSame(4, $this->db->fetchValue(Sql::select("SELECT WIDTH_BUCKET(NEXT VALUE FOR {$numbers}, 1, 11, 10) AS n")));
        self::assertSame(5, $this->next($numbers));
    }

    #[TestDox('RETURNING gives the number that was written, and identity() its own id')]
    public function testReturning(): void
    {
        $this->db->execute(new CreateSequence($numbers = new Sequence('sq_numbers', start: 7)));
        $rows = $this->db->fetchAll(Sql::statement("INSERT INTO {$this->invoices} (number, name) VALUES (NEXT VALUE FOR {$numbers}, 'a'), (NEXT VALUE FOR {$numbers}, 'b') RETURNING id, number"));
        usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
        self::assertSame([['id' => 1, 'number' => 7], ['id' => 2, 'number' => 8]], $rows);

        $insert = (new Rows())->insert($this->invoices, ['number' => $numbers->next()]);
        self::assertSame([['id' => 3]], $this->db->fetchAll($insert->select(['id' => $this->invoices->id])));
        self::assertSame([7, 8, 9], $this->numbers());
    }

    #[TestDox('A number is not given back by ROLLBACK, and nobody waits for the transaction that took it')]
    public function testTransactions(): void
    {
        $this->db->execute(new CreateSequence($numbers = new Sequence('sq_numbers')));
        $other = static::connect();
        $ask = new SelectQuery(['n' => $numbers->next()]);
        $this->db->begin();
        self::assertSame(1, $this->next($numbers));
        $start = microtime(true);
        self::assertSame(2, $other->fetchValue($ask));
        self::assertSame(3, $this->next($numbers));
        self::assertSame(4, $other->fetchValue($ask));
        self::assertLessThan(1.0, microtime(true) - $start);
        $this->db->rollBack();
        self::assertSame(5, $this->next($numbers));
    }

    #[TestDox('Started again: from its own beginning, or from another number this once')]
    public function testRestart(): void
    {
        $numbers = new Sequence('sq_numbers', start: 100, step: 5);
        $this->db->execute(Sql::statement('CREATE SEQUENCE sq_numbers START WITH 100 INCREMENT BY 5'));
        self::assertSame([100, 105], [$this->next($numbers), $this->next($numbers)]);
        $this->db->execute(new RestartSequence($numbers, with: 1000));
        self::assertSame([1000, 1005], [$this->next($numbers), $this->next($numbers)]);
        // known by its name alone, it knows its beginning itself
        $this->db->execute(Sql::statement('ALTER SEQUENCE sq_numbers RESTART'));
        self::assertSame([100, 105], [$this->next($numbers), $this->next($numbers)]);
        // there already: goes on
        $this->db->execute(new CreateSequence(new Sequence('sq_numbers', start: 1), ifNotExists: true));
        self::assertSame(110, $this->next($numbers));
    }

    #[TestDox('Down, from zero, below zero; read back with the schema, apart from tables, functions and the ids of columns')]
    public function testSchema(): void
    {
        $this->db->execute(new CreateSequence($down = new Sequence('sq_down', start: 1, step: -1)));
        $this->db->execute(new CreateSequence($zero = new Sequence('sq_zero', start: 0)));
        self::assertSame([1, 0, -1], [$this->next($down), $this->next($down), $this->next($down)]);
        self::assertSame([0, 1], [$this->next($zero), $this->next($zero)]);
        self::assertSame(-1, (new Sequence('x', step: -3))->start);

        $schema = $this->db->schema();
        $read = array_values(array_filter($schema->sequences(), static fn (Sequence $s): bool => str_starts_with($s->name, 'sq_')));
        self::assertEquals([$down, $zero], $read);
        self::assertSame([], preg_grep('/^sq_(down|zero)/', [...$schema->tables(), ...$schema->functions()]));

        $this->db->execute(new DropSequence($down));
        $this->db->execute(Sql::statement('DROP SEQUENCE IF EXISTS sq_down'));
        $this->db->execute(new DropSequence($zero));
        $this->expectException(QueryException::class);
        $this->next($down);
    }

    #[TestDox('A DEFAULT of the next number: PostgreSQL; MySQL refuses')]
    public function testDefault(): void
    {
        $numbers = new Sequence('sq_numbers', start: 3);
        $this->db->execute(new CreateSequence($numbers));
        $this->db->execute(new DropTable([$this->invoices]));
        $table = new Table('sq_invoices', columns: ['number' => Column::bigInt()->default($numbers->next()), 'name' => Column::varchar(20)]);

        if ($this->db->family() === 'mysql') {
            $this->expectException(PlacementException::class);
            $this->expectExceptionMessage('$sequence->next() in the insert');
        }

        $this->db->execute(new CreateTable($table));
        $this->db->execute((new Rows())->insert($table, ['name' => 'a']));
        self::assertSame(3, $this->db->fetchValue(Sql::select("SELECT number FROM {$table}")));
        $this->db->execute(new DropSequence($numbers, cascade: true));
    }
}
