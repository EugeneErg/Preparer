<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Schema\NamedLock;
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

    abstract protected static function dsn(): string;

    protected function setUp(): void
    {
        $dsn = getenv(static::dsn());

        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        [$this->one, $this->two] = [new Connection(new PDO($dsn)), new Connection(new PDO($dsn))];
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

    #[DataProvider('refused')]
    #[TestDox('What is not said is not guessed')]
    public function testRefused(string $sql, string $message): void
    {
        $this->expectException(SyntaxException::class);
        $this->expectExceptionMessage($message);
        Sql::select($sql); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
    }

    /** @return iterable<string, array{string, string}> */
    public static function refused(): iterable
    {
        yield 'how long' => ["SELECT GET_LOCK('report') AS t", 'how long to wait'];
        yield 'no name' => ["SELECT GET_LOCK('', 1) AS t", 'without a name'];
        yield 'a name to come' => ['SELECT GET_LOCK(:name, 1) AS t', 'given with the text'];
        yield 'less than nothing' => ["SELECT GET_LOCK('a', -5) AS t", 'To wait -5'];
        yield 'release and wait' => ["SELECT RELEASE_LOCK('a', 1) AS t", 'the name alone'];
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
