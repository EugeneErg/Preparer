<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Enum\TableLock;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Query\LockTable;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\NamedLock;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use EugeneErg\Preparer\Type\BooleanType;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Tests\Connection;

/** Locks (docs/locks.md), by two connections. */
abstract class LocksResultsTestCase extends TestCase
{
    private ?Connection $one = null;

    private ?Connection $two = null;

    private ?PDO $pdo = null;

    abstract protected static function dsn(): string;

    protected function setUp(): void
    {
        $dsn = getenv(static::dsn());

        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $this->pdo = new PDO($dsn);
        [$this->one, $this->two] = [new Connection(new PDO($dsn)), new Connection($this->pdo)];
    }

    protected function tearDown(): void
    {
        $this->two = $this->pdo = null; // what it held is free
        $this->one?->execute(new DropTable([new Table('l_rows')], ifExists: true));
    }

    #[TestDox('Taken by one connection it is not given to another, waited for or not; as many times as taken, so many released')]
    public function testNamed(): void
    {
        $lock = new NamedLock("отчёт 'за год'\\");
        self::assertTrue($this->done($this->one(), $lock->take()));
        self::assertTrue($this->done($this->one(), $lock->take(0)));
        self::assertFalse($this->done($this->two(), $lock->take(0)));
        $since = microtime(true);
        self::assertFalse($this->done($this->two(), $lock->take(1)));
        self::assertGreaterThan(0.9, microtime(true) - $since);
        self::assertFalse($this->done($this->two(), $lock->release()), 'not its own');
        self::assertTrue($this->done($this->one(), $lock->release()));
        self::assertFalse($this->done($this->two(), $lock->take(0)));
        self::assertTrue($this->done($this->one(), $lock->release()));
        self::assertFalse($this->done($this->one(), $lock->release()));
        self::assertTrue($this->done($this->two(), $lock->take(1)));
    }

    #[TestDox('The name is taken as it is written: its case, its length, two of them at once')]
    public function testNames(): void
    {
        self::assertTrue($this->done($this->one(), (new NamedLock('report'))->take(0)));
        self::assertTrue($this->done($this->one(), (new NamedLock(str_repeat('long', 50)))->take(0)));
        self::assertTrue($this->done($this->two(), (new NamedLock('Report'))->take(0)));
        self::assertFalse($this->done($this->two(), (new NamedLock('report'))->take(0)));
    }

    #[TestDox('It is of no transaction: ROLLBACK leaves it; the end of the connection gives it back')]
    public function testLife(): void
    {
        $lock = new NamedLock('of the connection');
        $this->one()->begin();
        self::assertTrue($this->done($this->one(), $lock->take(0)));
        $this->one()->rollBack();
        self::assertFalse($this->done($this->two(), $lock->take(0)));
        $this->one = null;
        self::assertTrue($this->done($this->two(), $lock->take(2)));
    }

    #[TestDox('In a string: GET_LOCK, RELEASE_LOCK')]
    public function testString(): void
    {
        $lock = new NamedLock('report');
        self::assertSame([['t' => true]], $this->one()->fetchAll(Sql::select("SELECT GET_LOCK('report', 0) AS t")));
        self::assertSame([['t' => false]], $this->two()->fetchAll(Sql::select("SELECT GET_LOCK({$lock}, 0) AS t")));
        self::assertSame([['t' => true]], $this->one()->fetchAll(Sql::select('SELECT RELEASE_LOCK(:name) AS t', ['name' => 'report'])));
        self::assertSame([['t' => true]], $this->two()->fetchAll(Sql::select("SELECT GET_LOCK('report', -1) AS t")));
    }

    #[TestDox('EXCLUSIVE: others read and do not write; SHARE: they lock it so too; free after the transaction')]
    public function testTable(): void
    {
        $table = $this->table();
        $this->impatient($this->pdo ?? throw new \LogicException('No connection.'));

        foreach ([[new LockTable($table), false], [Sql::statement("LOCK TABLE {$table} IN SHARE MODE"), true]] as [$lock, $shared]) {
            $this->one()->begin();
            $this->one()->fetchAll(Sql::select('SELECT id FROM l_rows'));
            $this->one()->execute($lock);
            self::assertCount(2, $this->two()->fetchAll(Sql::select('SELECT id FROM l_rows')));

            foreach (['UPDATE l_rows SET note = note WHERE id = 1', "INSERT INTO l_rows (id, n, note) VALUES (9, 9, 'x')", 'DELETE FROM l_rows WHERE id = 2'] as $change) {
                self::assertFalse($this->passes(Sql::statement($change)), $change);
            }

            self::assertSame($shared, $this->passes(new LockTable([$table], TableLock::Share, noWait: true)));
            self::assertFalse($this->passes(new LockTable($table, noWait: true)));
            $this->one()->rollBack();
            self::assertTrue($this->passes(new LockTable($table, noWait: true)));
        }
    }

    #[TestDox('An empty table is held too')]
    public function testEmptyTable(): void
    {
        $this->table();
        $this->one()->execute(Sql::statement('DELETE FROM l_rows'));
        $this->impatient($this->pdo ?? throw new \LogicException('No connection.'));
        $this->one()->begin();
        $this->one()->execute(Sql::statement('LOCK TABLE l_rows IN EXCLUSIVE MODE NOWAIT'));
        self::assertFalse($this->passes(Sql::statement("INSERT INTO l_rows (id, n, note) VALUES (9, 9, 'x')")));
        $this->one()->rollBack();
    }

    #[TestDox('Without a transaction it would hold nothing: refused')]
    public function testTableOutside(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('none is open');
        $this->one()->execute(new LockTable($this->table()));
    }

    #[DataProvider('refused')]
    #[TestDox('What is not said is not guessed')]
    public function testRefused(string $sql, string $message): void
    {
        $this->expectException(SyntaxException::class);
        $this->expectExceptionMessage($message);
        Sql::statement($sql); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
    }

    /** @return iterable<string, array{string, string}> */
    public static function refused(): iterable
    {
        yield 'how long' => ["SELECT GET_LOCK('report') AS t", 'how long to wait'];
        yield 'no name' => ["SELECT GET_LOCK('', 1) AS t", 'without a name'];
        yield 'a name to come' => ['SELECT GET_LOCK(:name, 1) AS t', 'given with the text'];
        yield 'less than nothing' => ["SELECT GET_LOCK('a', -5) AS t", 'To wait -5'];
        yield 'what is left to others' => ['LOCK TABLE l_rows', 'IN EXCLUSIVE MODE'];
        yield 'release and wait' => ["SELECT RELEASE_LOCK('a', 1) AS t", 'the name alone'];
    }

    /** @return Table<array{id: Column<\EugeneErg\Preparer\Type\NumericType>, n: Column<\EugeneErg\Preparer\Type\NumericType>, note: Column<\EugeneErg\Preparer\Type\StringType>}> */
    private function table(): Table
    {
        // an index has all that counting needs: the rows themselves are to be locked all the same
        $table = new Table('l_rows', columns: ['id' => Column::integer()->primaryKey(), 'n' => Column::integer(), 'note' => Column::varchar(200)]);
        $this->one()->execute(new DropTable([$table], ifExists: true));
        $this->one()->execute(new CreateTable($table));
        $this->one()->execute(Sql::statement('CREATE INDEX l_rows_n ON l_rows (n)'));
        $this->one()->execute(Sql::statement("INSERT INTO l_rows (id, n, note) VALUES (1, 1, 'a'), (2, 2, 'b')"));

        return $table;
    }

    /** To wait for a lock a second and no more. */
    abstract protected function impatient(PDO $db): void;

    private function passes(Statement $statement): bool
    {
        $this->two()->begin();

        try {
            $this->two()->execute($statement);

            return true;
        } catch (QueryException) {
            return false;
        } finally {
            $this->two()->rollBack();
        }
    }

    private function done(Connection $db, BooleanType $what): mixed
    {
        return $db->fetchAll(new SelectQuery(['done' => $what]))[0]['done'];
    }

    private function one(): Connection
    {
        return $this->one ?? throw new \LogicException('No connection.');
    }

    private function two(): Connection
    {
        return $this->two ?? throw new \LogicException('No connection.');
    }
}
