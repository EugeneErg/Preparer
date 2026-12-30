<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Sql;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Tests\Connection;

/** Joins and queries inside others that once gave other rows than the same query written by hand, or were refused. */
final class JoinedAnswersTest extends TestCase
{
    /** @var array<string, Connection> */
    private array $databases = [];

    /** @return iterable<string, array{string, list<string>}> */
    public static function queries(): iterable
    {
        $common = "(SELECT p.n AS id, p.k AS k FROM {b} p WHERE p.k = 'x' INTERSECT SELECT r.g AS id, r.k AS k FROM {b} r) q";

        yield 'INTERSECT tells NULL from a value' => ["SELECT q.id, q.k FROM $common", []];
        yield 'EXCEPT tells NULL from a value' => [
            "SELECT q.id, q.k FROM (SELECT p.n AS id, p.k AS k FROM {b} p WHERE p.k = 'x' EXCEPT SELECT r.g AS id, r.k AS k FROM {b} r) q",
            ['3|x', '5|x'],
        ];
        yield 'INTERSECT joined to' => [
            'SELECT q.id, q.k FROM (SELECT p.id AS id, p.g AS g, p.g AS n, p.k AS k FROM (SELECT o.g AS id, o.g AS g, o.n AS n, o.k AS k FROM {a} o UNION SELECT r.id AS id, r.g AS g, r.n AS n, r.k AS k FROM {b} r) p '
                . 'INTERSECT SELECT s.id AS id, s.id AS g, s.id AS n, s.k AS k FROM {a} s) q JOIN {a} t ON t.n = q.n AND q.g > (t.g * 2)',
            [],
        ];
        yield 'a source of an inner query read by EXISTS' => ['SELECT a.id FROM (FROM {a} a) q WHERE EXISTS (FROM {b} b WHERE b.n = a.g)', []];
        yield 'an aggregate of groups read by EXISTS' => [
            'SELECT a.g, q.max(a.n) AS m FROM (FROM {a} a GROUP BY a.g) q WHERE EXISTS (FROM {b} b WHERE b.n = q.max(a.n))',
            ['1|5', '2|5', 'NULL|0'],
        ];
        yield 'an aggregate of groups in the condition of CORRELATE' => [
            'SELECT a.g, q.max(a.n) AS m, b.count() AS c FROM (FROM {a} a GROUP BY a.g) q CORRELATE {b} b ON b.n = q.max(a.n)',
            ['1|5|1', '2|5|1', '7|-2|0', 'NULL|0|1'],
        ];
        yield 'FULL JOIN of the first rows of a join' => [
            'SELECT a.id, b.id AS b, c.id AS c FROM (FROM {a} a LEFT JOIN {b} b ON b.g = a.id ORDER BY a.id, b.id FETCH FIRST 2 ROWS ONLY) q FULL JOIN {b} c ON c.id = b.id',
            ['1|1|1', '1|2|2', 'NULL|NULL|3', 'NULL|NULL|4', 'NULL|NULL|5'],
        ];
        yield 'ordered by a window of a row that may be missing' => [
            'SELECT b.id, q.count(a.g) OVER (PARTITION BY a.n) AS c FROM {b} b LEFT JOIN (FROM {a} a) q ON a.id = b.g ORDER BY c DESC NULLS LAST, b.id LIMIT 2',
            ['1|2', '2|2'],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('queries')]
    #[TestDox('$_dataName')]
    public function testQuery(string $sql, array $expected): void
    {
        foreach ($this->databases as $name => $db) {
            $sources = ['{a}' => (string) self::table('joined_a'), '{b}' => (string) self::table('joined_b')];
            $rows = array_map(static fn (array $row): string => implode('|', array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : 'NULL', $row)), $db->fetchAll(Sql::statement(strtr($sql, $sources)))); // @phpstan-ignore preparer.sqlNotLiteral (made by the test)
            sort($rows);
            self::assertSame($expected, $rows, $name);
        }
    }

    protected function setUp(): void
    {
        foreach (['PREPARER_PG_DSN', 'PREPARER_MYSQL_DSN'] as $dsn) {
            $of = getenv($dsn);
            $db = $this->databases[$dsn] = new Connection(new PDO($of !== false && $of !== '' ? $of : self::markTestSkipped("No database configured: $dsn.")));
            $db->execute(new DropTable([self::table('joined_a'), self::table('joined_b')], ifExists: true));
            $row = static fn (int $id, ?int $g, int $n, ?string $k): array => ['id' => $id, 'g' => $g, 'n' => $n, 'k' => $k];

            foreach ([
                'joined_a' => new Values($row(1, 1, 5, 'x'), $row(2, 1, 3, null), $row(3, 2, 3, 'y'), $row(4, null, 0, 'x'), $row(5, 7, -2, 'z'), $row(6, 2, 5, 'x')),
                'joined_b' => new Values($row(1, 1, 5, 'x'), $row(2, 1, 8, 'y'), $row(3, 3, 3, null), $row(4, null, 3, 'x'), $row(5, 2, 0, 'z')),
            ] as $name => $rows) {
                $db->execute(new CreateTable(self::table($name)));
                $db->execute(new InsertQuery(self::table($name), $rows));
            }
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->databases as $db) {
            $db->execute(new DropTable([self::table('joined_a'), self::table('joined_b')], ifExists: true));
        }
    }

    /** @return Table<*> */
    private static function table(string $name): Table
    {
        return new Table($name, columns: ['id' => Column::integer()->primaryKey(), 'g' => Column::integer()->nullable(), 'n' => Column::integer(), 'k' => Column::varchar(20)->nullable()]);
    }
}
