<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Database\Connection;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\CreateTableAs;
use EugeneErg\Preparer\Ddl\CreateView;
use EugeneErg\Preparer\Ddl\DropIndex;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Ddl\DropView;
use EugeneErg\Preparer\Ddl\RenameTable;
use EugeneErg\Preparer\Ddl\TruncateTable;
use EugeneErg\Preparer\Query\DeleteQuery;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ReferenceAction;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\View;
use EugeneErg\Preparer\Sql;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** The life of a schema on a real database, every statement built by the library. */
abstract class DdlResultsTestCase extends TestCase
{
    private ?Connection $db = null;

    abstract protected static function connect(): ?PDO;

    /** A clean place: drops what an earlier run left. */
    abstract protected static function prepare(PDO $pdo): void;

    protected function setUp(): void
    {
        $pdo = static::connect();

        if ($pdo === null) {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        static::prepare($pdo);
        $this->db = new Connection($pdo);
    }

    #[TestDox('Create, fill, constrain, alter, index, view, copy, truncate, rename, drop')]
    public function testLifecycle(): void
    {
        $db = $this->db ?? throw new \LogicException('No connection.');
        $users = new Table('ddl_users', columns: [
            'id' => Column::bigInt()->identity()->primaryKey(),
            'email' => Column::varchar(255)->notNull()->unique(),
            'name' => Column::text()->nullable(),
            'balance' => Column::decimal(12, 2)->notNull()->default(0),
            'active' => Column::boolean()->notNull()->default(true),
            'created_at' => Column::timestamp()->notNull()->default(Sql::now()),
        ]);
        $users->check($users->balance->greaterOrEquals(0), 'ddl_users_balance_check');
        $orders = new Table('ddl_orders', columns: [
            'id' => Column::bigInt()->identity()->primaryKey(),
            'user_id' => Column::bigInt()->notNull()->references($users->id, onDelete: ReferenceAction::Cascade),
            'total' => Column::decimal(10, 2)->notNull(),
        ]);

        $db->execute(new CreateTable($users));
        $db->execute(new CreateTable($orders));

        // identity and defaults
        $db->execute((new InsertQuery($users))->set(['email' => 'ann@x.test', 'name' => 'Ann']));
        $db->execute((new InsertQuery($users))->set(['email' => 'bob@x.test', 'name' => 'Bob', 'balance' => 10]));
        $ann = $db->fetchOne((new SelectQuery())->from($users)->where($users->email->equals('ann@x.test'))
            ->select(['id' => $users->id, 'balance' => $users->balance, 'active' => $users->active, 'created' => $users->created_at]));
        self::assertSame([1, '0.00', true], [$ann['id'] ?? null, $ann['balance'] ?? null, $ann['active'] ?? null]);
        self::assertInstanceOf(\DateTimeImmutable::class, $ann['created'] ?? null);

        // CHECK and UNIQUE hold
        foreach ([['email' => 'neg@x.test', 'balance' => -1], ['email' => 'ann@x.test']] as $row) {
            try {
                $db->execute((new InsertQuery($users))->set($row));
                self::fail('The database accepted a row the constraints forbid.');
            } catch (QueryException) {
            }
        }

        // the foreign key cascades
        $db->execute((new InsertQuery($orders))->set(['user_id' => 1, 'total' => 5]));
        $db->execute((new DeleteQuery($users))->where($users->id->equals(1)));
        self::assertSame(0, $db->fetchValue(Sql::select("SELECT COUNT(*) AS n FROM {$orders}")));

        // alter
        $db->execute(new AlterTable($users, [
            'phone' => Column::varchar(20)->nullable()->unique(),
            'name' => Column::rename('full_name'),
            'balance' => Column::decimal(14, 2)->notNull()->default(1)->change(),
        ]));
        $altered = new Table('ddl_users', columns: [
            'id' => Column::bigInt(), 'email' => Column::varchar(255), 'full_name' => Column::text()->nullable(),
            'balance' => Column::decimal(14, 2)->nullable(), 'phone' => Column::varchar(20)->nullable(),
        ]);
        $db->execute((new InsertQuery($altered))->set(['email' => 'cid@x.test', 'full_name' => 'Cid', 'phone' => '+1']));
        self::assertSame(
            [['full_name' => 'Bob', 'balance' => '10.00'], ['full_name' => 'Cid', 'balance' => '1.00']],
            $db->fetchAll((new SelectQuery())->from($altered)->orderBy($altered->id)
                ->select(['full_name' => $altered->full_name, 'balance' => $altered->balance])),
        );

        // index, view, copy
        $db->execute(new CreateIndex('ddl_users_name', $altered, [$altered->email->lower()]));
        $db->execute(new DropIndex('ddl_users_name', $altered));
        $view = new View('ddl_rich', (new SelectQuery())->from($altered)->where($altered->balance->greater(5))
            ->select(['name' => $altered->full_name]));
        $db->execute(new CreateView($view));
        self::assertSame([['name' => 'Bob']], $db->fetchAll((new SelectQuery())->from($view)->select(['name' => $view->name])));
        $db->execute(new DropView($view));
        $copy = new Table('ddl_copy');
        $db->execute(new CreateTableAs($copy, (new SelectQuery())->from($altered)->where($altered->phone->equals('+1'))
            ->select(['email' => $altered->email])));
        self::assertSame([['email' => 'cid@x.test']], $db->fetchAll(Sql::select("SELECT {$copy}.email FROM {$copy}")));

        // truncate restarts the numbering; rename; drop
        $db->execute(new DropTable([$orders]));
        $db->execute(new TruncateTable($altered));
        $db->execute((new InsertQuery($altered))->set(['email' => 'new@x.test']));
        self::assertSame(1, $db->fetchValue((new SelectQuery())->from($altered)->select(['id' => $altered->id])));
        $db->execute(new RenameTable($altered, 'ddl_people'));
        $people = new Table('ddl_people');
        self::assertSame('new@x.test', $db->fetchValue(Sql::select("SELECT {$people->getString('email')} AS email FROM {$people}")));
        $db->execute(new DropTable([$people, $copy]));
    }
}
