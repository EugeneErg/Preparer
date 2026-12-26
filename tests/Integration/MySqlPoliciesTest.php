<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Ddl\CreateFunction;
use EugeneErg\Preparer\Ddl\CreatePolicy;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\CreateView;
use EugeneErg\Preparer\Enum\CheckOption;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\DbFunction;
use EugeneErg\Preparer\Schema\SessionVariable;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\View;
use EugeneErg\Preparer\Sql;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Tests\Connection;

/** What is instead of policies in MySQL (docs/policies.md). Skipped unless PREPARER_MYSQL_DSN is set. */
final class MySqlPoliciesTest extends TestCase
{
    #[TestDox('No policies; a view of the rows of the user keeps the rest unseen and unwritten')]
    public function testView(): void
    {
        $dsn = getenv('PREPARER_MYSQL_DSN');

        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('No database configured for ' . self::class . '.');
        }

        $pdo = new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db = new Connection($pdo);
        $clean = static function () use ($pdo): void {
            foreach (['VIEW IF EXISTS p_my_orders', 'TABLE IF EXISTS p_orders', 'FUNCTION IF EXISTS p_user'] as $what) {
                $pdo->exec('DROP ' . $what);
            }
        };
        $clean();

        try {
            $user = new SessionVariable('app.user_id', Column::integer());
            $orders = new Table('p_orders', columns: ['id' => Column::integer()->primaryKey(), 'user_id' => Column::integer()]);
            $db->execute(new CreateTable($orders));

            try {
                $db->execute(new CreatePolicy('own', $orders, static fn (Table $o) => $o->getInteger('user_id')->equals($user())));
                self::fail('It has not failed.');
            } catch (PlacementException $e) {
                self::assertStringContainsString('docs/policies.md', $e->getMessage());
            }

            $whose = new DbFunction('p_user', [], returns: Column::integer(), body: static fn () => $user());
            $db->execute(new CreateFunction($whose));
            $rows = (new Rows())->from($orders);
            $db->execute(new CreateView(new View('p_my_orders', new SelectQuery(
                ['id' => $orders->id, 'user_id' => $orders->user_id],
                $rows->where($orders->user_id->equals($whose())),
            ), checkOption: CheckOption::Cascaded)));
            $pdo->exec('INSERT INTO p_orders VALUES (1, 5), (2, 6)');
            $db->execute($user->set(5));
            $db->execute(Sql::statement('INSERT INTO p_my_orders (id, user_id) VALUES (3, 5)'));
            self::assertSame([1, 3], array_column($db->fetchAll(Sql::select('SELECT id FROM p_my_orders ORDER BY id')), 'id'));

            try {
                $db->execute(Sql::statement('INSERT INTO p_my_orders (id, user_id) VALUES (4, 6)'));
                self::fail('It has not failed.');
            } catch (QueryException $e) {
                self::assertStringContainsString('CHECK OPTION', $e->getMessage());
            }
        } finally {
            $clean();
        }
    }
}
