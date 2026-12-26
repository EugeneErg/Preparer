<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Access\CreateRole;
use EugeneErg\Preparer\Access\Grant;
use EugeneErg\Preparer\Access\Privilege;
use EugeneErg\Preparer\Access\Role;
use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\CreatePolicy;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropPolicy;
use EugeneErg\Preparer\Enum\RowSecurity;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\SessionVariable;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Tests\Connection;

/** Rights on rows (docs/policies.md). Skipped unless PREPARER_PG_DSN is set; needs a superuser. */
final class PostgresPoliciesTest extends TestCase
{
    private ?PDO $pdo = null;

    private ?Connection $db = null;

    protected function setUp(): void
    {
        $dsn = getenv('PREPARER_PG_DSN');

        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('No database configured for ' . self::class . '.');
        }

        $this->pdo = new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db = new Connection($this->pdo);
        $this->clean();
        $this->db->execute(new CreateRole(self::app()));

        foreach ([self::orders(), self::shares()] as $table) {
            $this->db->execute(new CreateTable($table));
            $this->db->execute(new Grant([Privilege::Select, Privilege::Insert, Privilege::Update, Privilege::Delete], $table, [self::app()]));
        }

        $this->pdo->exec('INSERT INTO p_orders VALUES (1, 5, 10), (2, 5, 20), (3, 6, 30); INSERT INTO p_shares VALUES (1, 3, 5)');
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null) {
            $this->pdo->exec('RESET ROLE');
            $this->clean();
        }
    }

    #[TestDox('Only the rows of the user are seen, changed and written; the policies are asked at once')]
    public function testOwn(): void
    {
        $user = self::user();
        $orders = self::orders();
        $this->db()->execute(new CreatePolicy('own', $orders, static fn (Table $o) => $o->getInteger('user_id')->equals($user())));
        $this->asApp(null);
        self::assertSame([], $this->ids()); // no one has said who it is
        $this->asApp(5);
        self::assertSame([1, 2], $this->ids());
        $this->db()->execute(Sql::statement('UPDATE p_orders SET total = 0'));
        $this->db()->execute(Sql::statement('INSERT INTO p_orders (id, user_id, total) VALUES (4, 5, 1)'));
        $this->fails(fn () => $this->db()->execute(Sql::statement('INSERT INTO p_orders (id, user_id, total) VALUES (5, 6, 1)')));
        $this->pdo()->exec('RESET ROLE');
        self::assertSame(30, $this->db()->fetchAll(Sql::select('SELECT total FROM p_orders o WHERE o.id = 3'))[0]['total']);

        // the same in a string, in place of it
        $this->db()->execute(Sql::statement("CREATE OR REPLACE POLICY own ON p_orders USING (user_id = {$user})"));
        $this->asApp(6);
        self::assertSame([3], $this->ids());

        $this->pdo()->exec('RESET ROLE');
        $this->db()->execute(new DropPolicy('own', $orders));
        $this->asApp(5);
        self::assertSame([], $this->ids()); // none is let through
        $this->pdo()->exec('RESET ROLE');
        $this->db()->execute(new AlterTable($orders, rowSecurity: RowSecurity::Off));
        $this->asApp(5);
        self::assertSame([1, 2, 3, 4], $this->ids());
    }

    #[TestDox('Another table is read by the condition: columns of the same names are not mixed up')]
    public function testShared(): void
    {
        $user = self::user();
        $orders = self::orders();
        $shares = self::shares();
        $this->db()->execute(new CreatePolicy('shared', $orders, static fn (Table $o, Rows $rows) => $rows->correlate(
            $shares,
            $shares->order_id->equals($o->getInteger('id'))->and($shares->user_id->equals($user())),
        )->exists(), for: Privilege::Select, to: [self::app()]));
        $this->asApp(5);
        self::assertSame([3], $this->ids());
        $this->fails(fn () => $this->db()->execute(Sql::statement('INSERT INTO p_orders (id, user_id, total) VALUES (5, 5, 1)')));

        $this->pdo()->exec('RESET ROLE');
        $this->db()->execute(Sql::statement("CREATE OR REPLACE POLICY shared ON p_orders FOR SELECT TO p_app
            USING (EXISTS (FROM p_shares s WHERE s.order_id = p_orders.id AND s.user_id = {$user}))"));
        $this->asApp(5);
        self::assertSame([3], $this->ids());
    }

    #[TestDox('One of the usual is enough, the restrictive holds beside; what a row may become is said apart')]
    public function testSeveral(): void
    {
        $orders = self::orders();
        $this->db()->execute(new CreatePolicy('small', $orders, static fn (Table $o) => $o->getInteger('total')->less(15), static fn (Table $o) => $o->getInteger('total')->less(100)));
        $this->db()->execute(new CreatePolicy('big', $orders, static fn (Table $o) => $o->getInteger('total')->greater(25)));
        $this->db()->execute(new CreatePolicy('not one', $orders, static fn (Table $o) => $o->getInteger('id')->equals(1)->not(), restrictive: true));
        $this->db()->execute(Sql::statement('CREATE POLICY added ON p_orders AS RESTRICTIVE FOR INSERT TO PUBLIC WITH CHECK (id > 10)'));
        $this->asApp(5);
        self::assertSame([3], $this->ids());
        $this->fails(fn () => $this->db()->execute(Sql::statement('INSERT INTO p_orders (id, user_id, total) VALUES (9, 5, 1)')));
        $this->db()->execute(Sql::statement('INSERT INTO p_orders (id, user_id, total) VALUES (11, 5, 50)'));
        self::assertSame([3, 11], $this->ids());
    }

    #[TestDox('The owner is let through, unless FORCED')]
    public function testOwner(): void
    {
        $orders = self::orders();
        $this->db()->execute(new CreatePolicy('none', $orders, static fn (Table $o) => $o->getInteger('id')->less(0)));
        $this->pdo()->exec('ALTER TABLE p_orders OWNER TO p_app');
        $this->asApp(5);
        self::assertSame([1, 2, 3], $this->ids());
        $this->db()->execute(new AlterTable($orders, rowSecurity: RowSecurity::Forced));
        self::assertSame([], $this->ids());
        $this->db()->execute(Sql::statement('ALTER TABLE p_orders NO FORCE ROW LEVEL SECURITY'));
        self::assertSame([1, 2, 3], $this->ids());
    }

    /** @param \Closure(): mixed $work */
    private function fails(\Closure $work): void
    {
        try {
            $work();
        } catch (QueryException $e) {
            self::assertStringContainsString('row-level security', $e->getMessage());

            return;
        }

        self::fail('It has not failed.');
    }

    private function asApp(?int $user): void
    {
        $this->pdo()->exec('SET ROLE p_app');
        $this->db()->execute(self::user()->set($user));
    }

    /** @return list<mixed> */
    private function ids(): array
    {
        return array_column($this->db()->fetchAll(Sql::select('SELECT id FROM p_orders ORDER BY id')), 'id');
    }

    /** @return SessionVariable<\EugeneErg\Preparer\Type\NumericType> */
    private static function user(): SessionVariable
    {
        return new SessionVariable('app.user_id', Column::integer());
    }

    private static function app(): Role
    {
        return new Role('p_app');
    }

    private static function orders(): Table
    {
        return new Table('p_orders', columns: ['id' => Column::integer()->primaryKey(), 'user_id' => Column::integer(), 'total' => Column::integer()]);
    }

    /** @return Table<array{id: Column<\EugeneErg\Preparer\Type\NumericType>, order_id: Column<\EugeneErg\Preparer\Type\NumericType>, user_id: Column<\EugeneErg\Preparer\Type\NumericType>}> */
    private static function shares(): Table
    {
        return new Table('p_shares', columns: ['id' => Column::integer()->primaryKey(), 'order_id' => Column::integer(), 'user_id' => Column::integer()]);
    }

    private function clean(): void
    {
        $this->pdo()->exec('DROP TABLE IF EXISTS p_orders, p_shares; DROP ROLE IF EXISTS p_app');
    }

    private function db(): Connection
    {
        return $this->db ?? throw new \LogicException('No connection.');
    }

    private function pdo(): PDO
    {
        return $this->pdo ?? throw new \LogicException('No connection.');
    }
}
