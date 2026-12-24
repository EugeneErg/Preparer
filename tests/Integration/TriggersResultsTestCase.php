<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\CreateTrigger;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Ddl\DropTrigger;
use EugeneErg\Preparer\Enum\Change;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Expression\RawSql;
use EugeneErg\Preparer\Query\DeleteQuery;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Routine\Row;
use EugeneErg\Preparer\Routine\TriggerBody;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ReferenceAction;
use EugeneErg\Preparer\Schema\SessionVariable;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Tests\Connection;

/** Triggers on a real database, the same in both (docs/triggers.md). */
abstract class TriggersResultsTestCase extends TestCase
{
    private ?PDO $pdo = null;

    private ?Connection $db = null;

    abstract protected static function dsn(): string;

    protected function setUp(): void
    {
        $dsn = getenv(static::dsn());

        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $this->db = new Connection($this->pdo = new PDO($dsn));
        $this->clean();

        foreach ([self::orders(), self::items(), self::log()] as $table) {
            $this->db->execute(new CreateTable($table));
        }
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            $this->clean();
        }
    }

    #[TestDox('A log of three changes: who, what was, what has become; only where the total is another')]
    public function testLog(): void
    {
        $user = new SessionVariable('app.user_id', Column::integer());
        $this->db()->execute($user->set(7));
        $this->db()->execute($this->logging($user));
        $this->change();
        self::assertSame($expected = [
            ['id' => 1, 'what' => 'INSERT', 'was' => null, 'became' => 5, 'user_id' => 7],
            ['id' => 2, 'what' => 'INSERT', 'was' => null, 'became' => 6, 'user_id' => 7],
            ['id' => 2, 'what' => 'UPDATE', 'was' => 6, 'became' => 7, 'user_id' => 7],
            ['id' => 1, 'what' => 'DELETE', 'was' => 5, 'became' => null, 'user_id' => 7],
            ['id' => 2, 'what' => 'DELETE', 'was' => 7, 'became' => null, 'user_id' => 7],
        ], $this->logged());

        // the same as SQL, over tables that are not described
        $this->db()->execute(Sql::statement("CREATE OR REPLACE TRIGGER log AFTER INSERT OR UPDATE OR DELETE ON t_orders FOR EACH ROW
            WHEN (NEW.total IS DISTINCT FROM OLD.total)
            INSERT INTO t_log (id, what, was, became, user_id) VALUES (COALESCE(NEW.id, OLD.id), TG_OP, OLD.total, NEW.total, {$user})"));
        $this->change();
        self::assertSame($expected, $this->logged());
    }

    #[TestDox('Made, made again, replaced by one with a mistake, replaced, dropped')]
    public function testLife(): void
    {
        $user = new SessionVariable('app.user_id', Column::integer());
        $this->db()->execute($this->logging($user));
        self::assertTrue($this->db()->isAtomic($this->logging($user)));
        $this->assertFails(fn () => $this->db()->execute($this->logging($user)), QueryException::class, 'already');
        $this->change();
        self::assertCount(5, $this->logged(), 'the one there has stayed');

        // a mistake is seen by the database only; the old one stays whole
        $family = $this->db()->family();
        $this->assertFails(fn () => $this->db()->execute(new CreateTrigger('log', self::orders(), static function (Row $new, Row $old, TriggerBody $b) use ($family): void {
            $b->execute((new InsertQuery(new Table('t_log')))->set(['id' => AbstractType::of(new RawSql('((', $family))]));
        }, after: [Change::Insert], orReplace: true)), QueryException::class, '((');
        $this->change();
        self::assertCount(5, $this->logged());

        $this->pdo()->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        $this->db()->execute(Sql::statement('CREATE OR REPLACE TRIGGER log AFTER DELETE ON t_orders FOR EACH ROW INSERT INTO t_log (id, what) VALUES (OLD.id, \'gone\')'));
        $this->change();
        self::assertSame([[1, 'gone'], [2, 'gone']], array_map(static fn (array $r): array => [$r['id'], $r['what']], $this->logged()));

        $this->db()->execute(new DropTrigger('log', self::orders()));
        $this->change();
        self::assertSame([], $this->logged());
        $this->assertFails(fn () => $this->db()->execute(new DropTrigger('log', self::orders())), \RuntimeException::class . '|' . \LogicException::class, 'log');
        $this->db()->execute(Sql::statement('DROP TRIGGER IF EXISTS log ON t_orders'));
        self::assertSame(['t_items', 't_log', 't_orders'], array_values(array_filter($this->db()->schema()->tables(), static fn (string $t): bool => str_starts_with($t, 't_'))));
    }

    #[TestDox('Before a change the new row is changed, or the change is refused')]
    public function testBefore(): void
    {
        $orders = self::orders();

        foreach ([
            new CreateTrigger('norm', $orders, static function (Row $new, Row $old, TriggerBody $b): void {
                $b->set($new->getString('note'), $new->getString('note')->upper());
                $b->if($new->getNumeric('total')->greater(100), static fn () => $b->fail('too much'));
            }, before: [Change::Insert, Change::Update]),
            Sql::statement("CREATE OR REPLACE TRIGGER norm BEFORE INSERT OR UPDATE ON {$orders} FOR EACH ROW BEGIN
                SET NEW.note = UPPER(NEW.note);
                IF NEW.total > 100 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'too much'; END IF;
            END"),
        ] as $trigger) {
            $this->db()->execute($trigger);
            $this->db()->execute(new DeleteQuery($orders));
            $this->db()->execute(Sql::insert("INSERT INTO {$orders} (id, total, note) VALUES (1, 5, 'a')"));
            $this->assertFails(fn () => $this->db()->execute(Sql::update("UPDATE {$orders} SET total = 500")), QueryException::class, 'too much');
            self::assertSame([['total' => 5, 'note' => 'A']], $this->db()->fetchAll(Sql::select("SELECT total, note FROM {$orders}")));
        }

        // a row being deleted is let go
        $this->db()->execute(Sql::statement('CREATE TRIGGER last BEFORE DELETE ON t_orders FOR EACH ROW DELETE FROM t_log WHERE t_log.id = OLD.id'));
        $this->db()->execute(new DeleteQuery($orders));
        self::assertSame([], $this->db()->fetchAll(Sql::select("SELECT id FROM {$orders}")));
    }

    #[TestDox('Rows deleted with their parent: by a trigger of the parent they are seen in MySQL, too')]
    public function testCascade(): void
    {
        $items = self::items();
        $this->db()->execute(new CreateTrigger('gone', $items, static fn (Row $new, Row $old, TriggerBody $b) => $b->execute(
            (new InsertQuery(self::log()))->set(['id' => $old->getInteger('id'), 'what' => $b->event()]),
        ), after: [Change::Delete]));
        $this->db()->execute(new CreateTrigger('items', self::orders(), static fn (Row $new, Row $old, TriggerBody $b) => $b->execute(
            (new DeleteQuery($items))->where($items->getInteger('order_id')->equals($old->getInteger('id'))),
        ), before: [Change::Delete]));
        $this->db()->execute(Sql::statement('INSERT INTO t_orders (id, total) VALUES (1, 5)'));
        $this->db()->execute(Sql::statement('INSERT INTO t_items (id, order_id) VALUES (10, 1), (11, 1)'));
        $this->db()->execute(new DeleteQuery(self::orders()));
        self::assertSame([10, 11], array_column($this->logged(), 'id'));
    }

    #[DataProvider('refused')]
    #[TestDox('Refused in both: $_dataName')]
    public function testRefused(string $sql, string $why): void
    {
        $this->assertFails(static fn () => Sql::statement(str_replace('orders!', self::orders()->__toString(), $sql)), SyntaxException::class, $why); // @phpstan-ignore preparer.sqlNotLiteral
    }

    /** @return iterable<string, array{string, string}> */
    public static function refused(): iterable
    {
        yield 'no such column' => ['CREATE TRIGGER t AFTER INSERT ON orders! FOR EACH ROW DELETE FROM t_log WHERE id = NEW.nope', 'has no column "nope"'];
        yield 'no old row' => ['CREATE TRIGGER t AFTER INSERT ON orders! FOR EACH ROW DELETE FROM t_log WHERE id = OLD.id', 'no old row'];
        yield 'the new row after the change' => ['CREATE TRIGGER t AFTER INSERT ON orders! FOR EACH ROW SET NEW.total = 1', 'before it is written'];
        yield 'the old row changed' => ['CREATE TRIGGER t BEFORE UPDATE ON orders! FOR EACH ROW SET OLD.total = 1', 'Only the new row'];
        yield 'RETURN' => ['CREATE TRIGGER t AFTER INSERT ON orders! FOR EACH ROW BEGIN RETURN 1; END', 'returns nothing'];
        yield 'OF without UPDATE' => ['CREATE TRIGGER t AFTER INSERT OF total ON orders! FOR EACH ROW DELETE FROM t_log', 'of an UPDATE'];
    }

    #[TestDox('What MySQL would do otherwise is refused there: UPDATE OF, its own table read after a change, or changed')]
    public function testOnlyPostgres(): void
    {
        $my = $this->db()->family() === 'mysql';

        foreach ([
            Sql::statement('CREATE TRIGGER a AFTER UPDATE OF total ON t_orders FOR EACH ROW INSERT INTO t_log (id) VALUES (NEW.id)'),
            Sql::statement('CREATE TRIGGER b AFTER INSERT ON t_orders FOR EACH ROW INSERT INTO t_log (id) SELECT COUNT(*) FROM t_orders'),
            Sql::statement('CREATE TRIGGER c AFTER DELETE ON t_orders FOR EACH ROW UPDATE t_orders SET total = 0 WHERE t_orders.total IS NULL'),
        ] as $trigger) {
            $my ? $this->assertFails(fn () => $this->db()->execute($trigger), PlacementException::class, 'docs/triggers.md') : $this->db()->execute($trigger);
        }

        // before a change both see the rows so far
        $this->db()->execute(Sql::statement('CREATE TRIGGER d BEFORE INSERT ON t_orders FOR EACH ROW SET NEW.note = (SELECT COUNT(*) || \'\' AS n FROM t_orders)'));
        $this->db()->execute(Sql::statement('INSERT INTO t_orders (id, total) VALUES (1, 1), (2, 2), (3, 3)'));
        self::assertSame(['0', '1', '2'], array_column($this->db()->fetchAll(Sql::select('SELECT id, note FROM t_orders ORDER BY id')), 'note'));
    }

    /** @return CreateTrigger<array{id: Column<\EugeneErg\Preparer\Type\NumericType>, total: Column<\EugeneErg\Preparer\Type\NumericType>, note: Column<\EugeneErg\Preparer\Type\StringType>}> */
    private function logging(SessionVariable $user): CreateTrigger
    {
        return new CreateTrigger(
            'log',
            self::orders(),
            static fn (Row $new, Row $old, TriggerBody $b) => $b->execute((new InsertQuery(self::log()))->set([
                'id' => $new->getInteger('id')->coalesce($old->getInteger('id')), 'what' => $b->event(),
                'was' => $old->getInteger('total'), 'became' => $new->getInteger('total'), 'user_id' => $user(),
            ])),
            after: [Change::Insert, Change::Update, Change::Delete],
            when: static fn (Row $new, Row $old): BooleanType => $new->getInteger('total')->same($old->getInteger('total'))->not(),
        );
    }

    private function change(): void
    {
        foreach (['INSERT INTO t_orders (id, total) VALUES (1, 5), (2, 6)', 'UPDATE t_orders SET total = total + id - 1', 'DELETE FROM t_orders WHERE id = 1', 'DELETE FROM t_orders'] as $sql) {
            $this->pdo()->exec($sql);
        }
    }

    /** @return list<array<string, mixed>> what has been logged; the log is empty then */
    private function logged(): array
    {
        $rows = $this->db()->fetchAll(Sql::select('SELECT id, what, was, became, user_id FROM t_log ORDER BY n'));
        $this->pdo()->exec('DELETE FROM t_log');

        return $rows;
    }

    /** @return Table<array{id: Column<\EugeneErg\Preparer\Type\NumericType>, total: Column<\EugeneErg\Preparer\Type\NumericType>, note: Column<\EugeneErg\Preparer\Type\StringType>}> */
    private static function orders(): Table
    {
        return new Table('t_orders', columns: ['id' => Column::integer()->primaryKey(), 'total' => Column::integer()->nullable(), 'note' => Column::varchar(50)->nullable()]);
    }

    private static function items(): Table
    {
        return new Table('t_items', columns: ['id' => Column::integer()->primaryKey(), 'order_id' => Column::integer()->references(self::orders()->id, ReferenceAction::Cascade)]);
    }

    private static function log(): Table
    {
        return new Table('t_log', columns: [
            'n' => Column::integer()->primaryKey()->identity(), 'id' => Column::integer(), 'what' => Column::varchar(10)->nullable(),
            'was' => Column::integer()->nullable(), 'became' => Column::integer()->nullable(), 'user_id' => Column::integer()->nullable(),
        ]);
    }

    private function clean(): void
    {
        $this->db()->execute(new DropTable([self::items(), self::orders(), self::log()], ifExists: true));
    }

    /** @param \Closure(): mixed $work */
    private function assertFails(\Closure $work, string $class, string $message): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            self::assertNotSame([], array_filter(explode('|', $class), static fn (string $c): bool => $e instanceof $c), $e::class . ' ' . $e->getMessage());
            self::assertStringContainsString($message, $e->getMessage());

            return;
        }

        self::fail('It has not failed.');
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
