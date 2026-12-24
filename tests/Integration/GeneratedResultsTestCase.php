<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Query\SelectQuery;
use Tests\Connection;
use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Point;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Query\UpdateQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use InvalidArgumentException;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** Columns the database computes: ->generated() (docs/ddl.md). */
abstract class GeneratedResultsTestCase extends TestCase
{
    private ?Connection $db = null;

    private ?PDO $pdo = null;

    private bool $mysql = false;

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
        $this->pdo = $pdo;
        $this->db = new Connection($pdo);
        $this->mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    private function db(): Connection
    {
        return $this->db ?? throw new LogicException('No connection.');
    }

    private static function items(): Table
    {
        return new Table('n_items', columns: [
            'id' => Column::integer()->primaryKey(),
            'price' => Column::decimal(10, 2),
            'amount' => Column::integer(),
            'name' => Column::varchar(20),
            'total' => Column::decimal(10, 2)->generated(static fn (Table $t) => $t->getNumeric('price')->times($t->getNumeric('amount'))),
            'low' => Column::varchar(20)->generated(static fn (Table $t) => $t->getString('name')->lower())->unique(),
            'dear' => Column::boolean()->generated(static fn (Table $t) => $t->getNumeric('price')->greater(100)),
            'kind' => Column::enum(['many', "o'ne"])->generated(static fn (Table $t) => Sql::case()->when($t->getNumeric('amount')->greater(1), 'many')->else("o'ne"))->nullable(),
        ]);
    }

    /** @return array<string, mixed>|null */
    private function row(Table $t): ?array
    {
        return $this->db()->fetchOne(new SelectQuery(['total' => $t->total, 'low' => $t->low, 'dear' => $t->dear, 'kind' => $t->kind], (new Rows())->from($t)));
    }

    #[TestDox('the database computes it, the column is read back with its expression, and the same table is made of it')]
    public function testGenerated(): void
    {
        $t = self::items();
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $row = ['id' => 1, 'price' => '60.50', 'amount' => 2, 'name' => 'ABC'];
        $this->db()->execute((new InsertQuery($t))->set($row));
        self::assertSame(['total' => '121.00', 'low' => 'abc', 'dear' => false, 'kind' => 'many'], $this->row($t));
        $this->db()->execute((new UpdateQuery($t))->set(['price' => '101', 'amount' => 1]));
        self::assertSame(['total' => '101.00', 'low' => 'abc', 'dear' => true, 'kind' => "o'ne"], $this->row($t));

        $read = $this->db()->schema()->table('n_items');
        self::assertNotNull($read);
        $sql = $this->db()->compile(new CreateTable($read))->sql;

        foreach (['total', 'low', 'dear', 'kind'] as $name) {
            self::assertNotNull($read->getColumns()[$name]->generated, $name);
            self::assertTrue($read->getColumns()[$name]->stored, $name);
        }

        $this->db()->execute(new DropTable([$read]));
        $this->db()->execute(new CreateTable($read));
        $again = $this->db()->schema()->table('n_items');
        self::assertNotNull($again);
        self::assertSame($sql, $this->db()->compile(new CreateTable($again))->sql);
        $this->db()->execute((new InsertQuery($again))->set($row));
        self::assertSame(['total' => '121.00', 'low' => 'abc', 'dear' => false, 'kind' => 'many'], $this->row($again));

        // nothing is written into it: an error before the database
        $one = new Table('n_items', columns: ['id' => Column::integer()->primaryKey(), 'total' => $t->getColumns()['total']]);

        foreach ([
            (new UpdateQuery($t))->set(['total' => 1]), (new InsertQuery($read))->set(['id' => 2, 'low' => 'x'] + $row),
            (new InsertQuery($one))->set(['id' => 1])->onConflictUpdate(['id'], ['total' => 5]),
        ] as $i => $query) {
            try {
                $this->db()->compile($query);
                self::fail('written #' . $i);
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('is a generated column', $e->getMessage());
            }
        }
    }

    #[TestDox('ALTER TABLE: added, retyped, made plain; an expression the library does not read stays the database\'s own')]
    public function testAlter(): void
    {
        $t = self::items();
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $this->db()->execute((new InsertQuery($t))->set(['id' => 1, 'price' => '60.50', 'amount' => 2, 'name' => 'ABC']));
        $this->db()->execute(new AlterTable($t, [
            'half' => Column::decimal(10, 2)->generated(static fn (Table $t) => $t->getNumeric('price')->divide(2)),
            'total' => $t->getColumns()['total']->withType(ColumnType::decimal(12, 1))->change(),
        ]));
        $this->db()->execute(new AlterTable($t, ['dear' => Column::boolean()->change()]));
        $read = $this->db()->schema()->table('n_items');
        self::assertNotNull($read);
        self::assertNull($read->getColumns()['dear']->generated);
        self::assertNotNull($read->getColumns()['total']->generated);
        self::assertSame(['total' => '121.0', 'half' => '30.25', 'dear' => false], $this->db()->fetchOne(new SelectQuery(['total' => $read->total, 'half' => $read->half, 'dear' => $read->dear], (new Rows())->from($read))));

        ($this->pdo ?? throw new LogicException('No connection.'))->exec($this->mysql
            ? 'ALTER TABLE n_items ADD hash char(32) GENERATED ALWAYS AS (MD5(name)) VIRTUAL'
            : 'ALTER TABLE n_items ADD hash char(32) GENERATED ALWAYS AS (md5(name)) STORED');
        $read = $this->db()->schema()->table('n_items');
        self::assertNotNull($read);
        self::assertSame(!$this->mysql, $read->getColumns()['hash']->stored);
        self::assertStringContainsStringIgnoringCase('GENERATED ALWAYS AS (md5(', $this->db()->compile(new CreateTable($read))->sql);
    }

    #[TestDox('stored: false — computed when read: MySQL; PostgreSQL has it from version 18 on')]
    public function testVirtual(): void
    {
        $t = new Table('n_virtual', columns: [
            'a' => Column::integer(),
            'b' => Column::integer()->generated(static fn (Table $t) => $t->getNumeric('a')->plus(1), stored: false),
        ]);

        if (!$this->mysql) {
            $this->expectException(PlacementException::class);
            $this->expectExceptionMessage('from version 18 on');
        }

        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute(new CreateTable($t));
        $this->db()->execute((new InsertQuery($t))->set(['a' => 4]));
        self::assertSame(['b' => 5], $this->db()->fetchOne(new SelectQuery(['b' => $t->b], (new Rows())->from($t))));
        self::assertFalse($this->db()->schema()->table('n_virtual')?->getColumns()['b']->stored);
    }

    #[TestDox('in the string syntax: STORED or VIRTUAL is written; a value of a type kept in another form')]
    public function testStrings(): void
    {
        $create = Sql::statement('CREATE TABLE n_text (id integer PRIMARY KEY, a integer NOT NULL, b integer GENERATED ALWAYS AS (a * 2 + 1) STORED NOT NULL)');
        $t = new Table('n_text');
        $this->db()->execute(new DropTable([$t], ifExists: true));
        $this->db()->execute($create);
        $this->db()->execute((new InsertQuery($t))->set(['id' => 1, 'a' => 4]));
        self::assertSame(['b' => 9], $this->db()->fetchOne(new SelectQuery(['b' => $t->b], (new Rows())->from($t))));

        foreach (['(a + 1) NOT NULL' => 'STORED — kept in the row, or VIRTUAL', '(z + 1) STORED NOT NULL' => 'no column "z"'] as $rest => $message) {
            try {
                $sql = 'CREATE TABLE v (a integer NOT NULL, b integer GENERATED ALWAYS AS ' . $rest . ')';
                Sql::statement($sql);
                self::fail($rest);
            } catch (SyntaxException | InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        foreach ([static fn () => Column::integer()->default(1)->generated(static fn (Table $t) => $t->getNumeric('a')), static fn () => Column::integer()->generated(static fn (Table $t) => $t->getNumeric('a'))->identity()] as $make) {
            try {
                $make();
                self::fail('computed and given');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        $p = new Table('n_points', columns: ['zone' => Column::circle(), 'center' => Column::point()->generated(static fn (Table $t) => $t->column('zone', Column::circle())->center())]);
        $this->db()->execute(new DropTable([$p], ifExists: true));
        $this->db()->execute(new CreateTable($p));
        $this->db()->execute((new InsertQuery($p))->set(['zone' => \EugeneErg\Preparer\Circle::of([1, 2], 3)]));
        self::assertEquals(['c' => Point::of(1, 2)], $this->db()->fetchOne(new SelectQuery(['c' => $p->center], (new Rows())->from($p))));
    }
}
