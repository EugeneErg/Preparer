<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\Connection;
use Tests\PdoAnswer;

/** Skipped unless PREPARER_MYSQL_DSN is set. */
final class MySqlMergeTest extends MergeResultsTestCase
{
    protected static function connect(): ?PDO
    {
        $dsn = getenv('PREPARER_MYSQL_DSN');

        return $dsn === false || $dsn === '' ? null : new PDO($dsn);
    }

    protected static function prepare(PDO $pdo): void
    {
    }

    #[DataProvider('steps')]
    #[TestDox('How many statements it takes: $_dataName')]
    public function testSteps(string $sql, int $count): void
    {
        $sent = 0;
        $pdo = self::connect() ?? self::fail('No database.');
        $merge = Sql::statement($sql); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
        $pdo->beginTransaction();
        (new MySqlCompiler())->plan($merge)->run(static function (CompiledQuery $query) use ($pdo, &$sent): PdoAnswer {
            $sent += str_contains($query->sql, 'users') && !str_contains($query->sql, 'information_schema') ? 1 : 0;
            $statement = $pdo->prepare($query->sql);
            $statement->execute($query->params);

            return new PdoAnswer($pdo, $statement);
        }, [], true);
        $pdo->rollBack();
        self::assertSame($count, $sent);
    }

    /** @return iterable<string, array{string, int}> */
    public static function steps(): iterable
    {
        $from = "MERGE INTO users u USING (VALUES (1, 'A'), (7, 'new')) v (id, name) ON v.id = u.id ";
        yield 'one action for each case' => [$from . 'WHEN MATCHED THEN UPDATE SET name = v.name WHEN NOT MATCHED THEN INSERT (id, name) VALUES (v.id, v.name) WHEN NOT MATCHED BY SOURCE THEN DELETE', 3];
        yield 'two for the pairs' => [$from . "WHEN MATCHED AND v.name = 'x' THEN DELETE WHEN MATCHED THEN UPDATE SET name = v.name WHEN NOT MATCHED THEN INSERT (id, name) VALUES (v.id, v.name)", 4];
    }

    #[DataProvider('notReturned')]
    #[TestDox('Not returned here, and nothing is changed: $_dataName')]
    public function testNotReturned(string $sql, string $message): void
    {
        $pdo = self::connect() ?? self::fail('No database.');
        $pdo->exec('DROP TABLE IF EXISTS numbered');
        $pdo->exec('CREATE TABLE numbered (id int AUTO_INCREMENT PRIMARY KEY, name varchar(20))');

        try {
            (new Connection($pdo))->fetchAll(Sql::statement($sql)); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
            self::fail('Not refused.');
        } catch (PlacementException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }

        foreach (['users' => 3, 'numbered' => 0] as $table => $count) {
            $rows = (new Rows())->from(new Table($table));
            self::assertEquals($count, (new Connection($pdo))->fetchValue($rows->select(['n' => $rows->count()])));
        }
    }

    #[TestDox('Another table may be read by what is returned')]
    public function testReturnedOfAnotherTable(): void
    {
        $sql = 'MERGE INTO users u USING (VALUES (1), (3)) v (id) ON v.id = u.id WHEN MATCHED THEN DELETE RETURNING u.id, EXISTS (FROM orders o WHERE o.user_id = u.id) AS ordered';
        self::assertSame([['id' => 1, 'ordered' => true], ['id' => 3, 'ordered' => false]], (new Connection(self::connect() ?? self::fail('No database.')))->fetchAll(Sql::statement($sql)));
    }

    /** @return iterable<string, array{string, string}> */
    public static function notReturned(): iterable
    {
        yield 'of the source' => ['MERGE INTO users u USING orders o ON o.id = u.id WHEN MATCHED THEN DELETE RETURNING u.id, o.total', '"total" of what MERGE returns'];
        yield 'before' => ['MERGE INTO users u USING orders o ON o.id = u.id WHEN MATCHED THEN DELETE RETURNING old.name', 'what a row was before it'];
        yield 'the table once more' => ['MERGE INTO users u USING orders o ON o.id = u.id WHEN MATCHED THEN DELETE RETURNING EXISTS (FROM users x WHERE x.id = 1) AS n', 'half changed'];
        yield 'a number the table gives' => ['MERGE INTO numbered n USING users u ON u.id = n.id WHEN NOT MATCHED THEN INSERT (name) VALUES (u.name) RETURNING n.id', 'the INSERT gives none'];
        yield 'a key kept otherwise' => ["MERGE INTO users u USING (VALUES (7.4)) v (id) ON v.id = u.id WHEN NOT MATCHED THEN INSERT (id, name) VALUES (v.id, 'x') RETURNING u.id", 'kept otherwise than it is given'];
    }
}
