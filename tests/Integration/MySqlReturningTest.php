<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Database\Connection;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;

/** Skipped unless PREPARER_MYSQL_DSN is set. */
final class MySqlReturningTest extends ReturningResultsTestCase
{
    protected static function connect(): ?PDO
    {
        $dsn = getenv('PREPARER_MYSQL_DSN');

        return $dsn === false || $dsn === '' ? null : new PDO($dsn);
    }

    protected static function prepare(PDO $pdo): void
    {
    }

    #[TestDox('The number of one row is told by the INSERT itself: nothing else is sent')]
    public function testNumberOnly(): void
    {
        $pdo = self::connect() ?? self::markTestSkipped('No database.');
        $db = new Connection($pdo);
        $orders = new Table('r_orders', columns: ['id' => Column::integer()->primaryKey()->identity(), 'total' => Column::integer()->nullable()]);
        $sent = static function () use ($pdo): array {
            $sent = [];

            foreach ($pdo->query("SHOW SESSION STATUS WHERE Variable_name IN ('Com_insert', 'Com_select', 'Com_begin', 'Com_savepoint')") ?: [] as $row) {
                $sent[$row['Variable_name']] = (int) $row['Value'];
            }

            return $sent;
        };
        $before = $sent();
        self::assertSame(4, $db->fetchValue((new InsertQuery($orders))->set(['total' => 5])->returning(['id' => $orders->id])));
        self::assertSame(['a' => 5, 'b' => 5], $db->fetchOne(Sql::insert("INSERT INTO {$orders} (id, total) VALUES (NULL, 6) RETURNING id AS a, id AS b")));
        self::assertSame(6, $db->fetchValue(Sql::insert("INSERT INTO {$orders} DEFAULT VALUES RETURNING id")));
        self::assertSame(1, $db->execute(Sql::insert("INSERT INTO {$orders} (total) VALUES (:t) RETURNING id"), ['t' => 7]));
        self::assertSame(['Com_begin' => 0, 'Com_insert' => 4, 'Com_savepoint' => 0, 'Com_select' => 0], array_combine(array_keys($before), array_map(static fn (int $now, int $was): int => $now - $was, $sent(), $before)));

        // anything more is read as before
        self::assertSame(['id' => 8, 'total' => 9], $db->fetchOne(Sql::insert("INSERT INTO {$orders} (total) VALUES (9) RETURNING id, total")));
        self::assertSame(50, $db->fetchValue(Sql::insert("INSERT INTO {$orders} (id, total) VALUES (50, 9) RETURNING id")));
        self::assertSame([5, 6, 7, 9, null], array_column($db->fetchAll(Sql::select("SELECT total FROM {$orders} WHERE id IN (4, 5, 6, 7, 8) ORDER BY total")), 'total'));
    }
}
