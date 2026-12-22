<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Compiler\Compiler;
use EugeneErg\Preparer\Database\Connection;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Query\DeleteQuery;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Query\UpdateQuery;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Runs INSERT / UPDATE / DELETE on a real database and checks the tables afterwards.
 * Fresh tables for every test: dml_users (Ann 3 orders, Bob 1, Cid none), dml_orders, dml_archive.
 */
abstract class ModifyResultsTestCase extends TestCase
{
    private ?PDO $pdo = null;

    abstract protected static function connect(): ?PDO;

    /** Drops and creates dml_users, dml_orders, dml_archive. */
    abstract protected static function createTables(PDO $pdo): void;

    abstract protected function compiler(): Compiler;

    protected function setUp(): void
    {
        $this->pdo = static::connect();

        if ($this->pdo === null) {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        static::createTables($this->pdo);
        $this->pdo->exec(<<<'SQL'
            INSERT INTO dml_users (id, name, orders_count) VALUES (1, 'Ann', 0), (2, 'Bob', 0), (3, 'Cid', 0);
            INSERT INTO dml_orders (id, user_id, total, status) VALUES
                (10, 1, 5, 'paid'), (11, 1, 7, 'new'), (12, 1, 9, 'paid'), (20, 2, 4, 'new');
            SQL);
    }

    #[TestDox('DEFAULT and (SELECT …) as values written: VALUES of one row and of several, SET')]
    public function testDefaultAndSubqueries(): void
    {
        foreach ([
            'INSERT INTO dml_users (id, name, orders_count) VALUES (4, (SELECT MAX(u.name) FROM dml_users u WHERE u.id < 3), DEFAULT)',
            "INSERT INTO dml_users (id, name, orders_count) VALUES (5, 'Eve', DEFAULT), (6, 'Fox', (SELECT COUNT(*) FROM dml_orders))",
            'UPDATE dml_users SET orders_count = (SELECT COUNT(*) FROM dml_orders o WHERE o.user_id = dml_users.id) WHERE id < 3',
        ] as $sql) {
            $this->execute(Sql::statement($sql));
        }

        self::assertSame([['1', 'Ann', '3'], ['2', 'Bob', '1'], ['3', 'Cid', '0'], ['4', 'Bob', '7'], ['5', 'Eve', '7'], ['6', 'Fox', '4']], $this->table('SELECT id, name, orders_count FROM dml_users'));

        $users = new Table('dml_users');
        $this->execute((new UpdateQuery($users))->set(['orders_count' => Sql::default()])->where($users->getInteger('id')->equals(6)));
        self::assertSame([['7']], $this->table('SELECT orders_count FROM dml_users WHERE id = 6'));
    }

    #[TestDox('D1. INSERT … SELECT copies the paid orders')]
    public function testInsertFromQuery(): void
    {
        $orders = new Table('dml_orders');
        $paid = (new SelectQuery())->from($orders)->where($orders->getString('status')->equals('paid'));
        $this->execute((new InsertQuery(new Table('dml_archive'), $paid))
            ->set(['id' => $orders->getInteger('id'), 'total' => $orders->getNumeric('total')]));

        self::assertSame([['10', '5'], ['12', '9']], $this->table('SELECT id, total FROM dml_archive'));
    }

    #[TestDox('D2. INSERT of one row')]
    public function testInsertValues(): void
    {
        $this->execute((new InsertQuery(new Table('dml_users')))->set(['id' => 4, 'name' => 'Dan', 'orders_count' => 0]));

        self::assertSame([['1'], ['2'], ['3'], ['4']], $this->table('SELECT id FROM dml_users'));
    }

    #[TestDox('D3. orders_count from a Correlate COUNT: 3, 1, 0')]
    public function testUpdateFromAggregate(): void
    {
        $users = new Table('dml_users');
        $orders = new Table('dml_orders');
        $ordersQ = (new SelectQuery())->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')));
        $this->execute((new UpdateQuery($users))->from($ordersQ, joinType: JoinType::Correlate)->set(['orders_count' => $ordersQ->count()]));

        self::assertSame([['Ann', '3'], ['Bob', '1'], ['Cid', '0']], $this->table('SELECT name, orders_count FROM dml_users'));
    }

    #[TestDox('D4. user_name copied from the joined user into every order')]
    public function testUpdateFromJoinedTable(): void
    {
        $orders = new Table('dml_orders');
        $users = new Table('dml_users');
        $this->execute((new UpdateQuery($orders))
            ->from($users, $users->getInteger('id')->equals($orders->getInteger('user_id')))
            ->set(['user_name' => $users->getString('name')]));

        self::assertSame(
            [['10', 'Ann'], ['11', 'Ann'], ['12', 'Ann'], ['20', 'Bob']],
            $this->table('SELECT id, user_name FROM dml_orders'),
        );
    }

    #[TestDox('D5. Only users with a paid order are renamed')]
    public function testUpdateFilteredByJoin(): void
    {
        $users = new Table('dml_users');
        $orders = new Table('dml_orders');
        $this->execute((new UpdateQuery($users))
            ->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')))
            ->where($orders->getString('status')->equals('paid'))
            ->set(['name' => 'vip']));

        self::assertSame([['1', 'vip'], ['2', 'Bob'], ['3', 'Cid']], $this->table('SELECT id, name FROM dml_users'));
    }

    #[TestDox('Connection: affected rows; RETURNING as typed rows where the dialect has it')]
    public function testConnection(): void
    {
        $db = new Connection($this->pdo ?? throw new \LogicException('No connection.'));
        $users = new Table('dml_users');
        $update = (new UpdateQuery($users))->where($users->getInteger('id')->in(1, 2))->set(['orders_count' => 7]);

        self::assertSame(2, $db->execute($update));

        if ($this->compiler() instanceof \EugeneErg\Preparer\Compiler\PostgresCompiler) {
            $users = new Table('dml_users');
            $delete = (new DeleteQuery($users))->where($users->getInteger('id')->equals(3))
                ->returning(['id' => $users->getInteger('id'), 'name' => $users->getString('name')]);
            self::assertSame([['id' => 3, 'name' => 'Cid']], $db->fetchAll($delete));
        }
    }

    #[TestDox('D6. Users without orders are deleted')]
    public function testDeleteByAggregate(): void
    {
        $users = new Table('dml_users');
        $orders = new Table('dml_orders');
        $ordersQ = (new SelectQuery())->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')));
        $this->execute((new DeleteQuery($users))->from($ordersQ, joinType: JoinType::Correlate)->where($ordersQ->count()->equals(0)));

        self::assertSame([['1'], ['2']], $this->table('SELECT id FROM dml_users'));
    }

    #[TestDox('D7. More than one candidate value: the database refuses, nothing is guessed')]
    public function testMoreThanOneRowFails(): void
    {
        $users = new Table('dml_users');
        $orders = new Table('dml_orders');

        $this->expectException(\PDOException::class);
        $this->execute((new UpdateQuery($users))
            ->from($orders, $orders->getInteger('user_id')->equals($users->getInteger('id')))
            ->set(['orders_count' => $orders->getInteger('id')]));
    }

    private function execute(Statement $statement): void
    {
        $compiled = $this->compiler()->compile($statement);
        $pdo = $this->pdo ?? throw new \LogicException('No connection.');
        $prepared = $pdo->prepare((string) preg_replace('/\$\d+/', '?', $compiled->sql));

        foreach ($compiled->params as $i => $value) {
            $prepared->bindValue($i + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }

        $prepared->execute();
    }

    /** @return list<list<string|null>> sorted rows as strings */
    private function table(string $sql): array
    {
        $pdo = $this->pdo ?? throw new \LogicException('No connection.');
        $statement = $pdo->query($sql);
        /** @var list<list<mixed>> $fetched */
        $fetched = $statement === false ? [] : $statement->fetchAll(PDO::FETCH_NUM);
        $rows = array_map(
            static fn (array $row): array => array_map(
                static fn (mixed $v): ?string => is_scalar($v) ? (string) $v : null,
                $row,
            ),
            $fetched,
        );
        sort($rows);

        return $rows;
    }
}
