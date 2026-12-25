<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Ddl\CreateTrigger;
use EugeneErg\Preparer\Ddl\DropTrigger;
use EugeneErg\Preparer\Enum\Change;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Routine\TriggerBody;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use EugeneErg\Preparer\Type\BooleanType;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/** Skipped unless PREPARER_PG_DSN is set. */
final class PostgresTriggersTest extends TriggersResultsTestCase
{
    protected static function dsn(): string
    {
        return 'PREPARER_PG_DSN';
    }

    #[TestDox('FOR EACH STATEMENT: once for all its rows; where there are no new ones or no old ones, they are none')]
    public function testStatement(): void
    {
        $trigger = new CreateTrigger(
            'sums',
            self::orders(),
            static function (Table $new, Table $old, TriggerBody $b): void {
                $rows = new Rows();
                [$are, $were] = [$rows->correlate($new), $rows->correlate($old)];
                $b->execute($rows->insert(self::log(), [
                    'id' => $are->count(), 'what' => $b->event(),
                    'was' => $were->sum($old->getInteger('total')), 'became' => $are->sum($new->getInteger('total')),
                ]));
            },
            after: [Change::Insert, Change::Update, Change::Delete],
            orReplace: true,
            forStatement: true,
        );
        $this->db()->execute($trigger);
        $this->db()->execute($trigger); // in place of itself
        $this->change();
        self::assertSame($expected = [
            ['id' => 2, 'what' => 'INSERT', 'was' => null, 'became' => 11, 'user_id' => null],
            ['id' => 2, 'what' => 'UPDATE', 'was' => 11, 'became' => 12, 'user_id' => null],
            ['id' => 0, 'what' => 'DELETE', 'was' => 5, 'became' => null, 'user_id' => null],
            ['id' => 0, 'what' => 'DELETE', 'was' => 7, 'became' => null, 'user_id' => null],
        ], $this->logged());

        $this->db()->execute(Sql::statement('CREATE OR REPLACE TRIGGER sums AFTER INSERT OR UPDATE OR DELETE ON t_orders
            REFERENCING NEW TABLE AS n OLD TABLE o FOR EACH STATEMENT
INSERT INTO t_log (id, what, was, became) SELECT x.COUNT(), TG_OP, o.SUM(o.total), x.SUM(x.total) FROM (VALUES (1)) AS v (k) CORRELATE n AS x CORRELATE o'));
        $this->change();
        self::assertSame($expected, $this->logged());

        $this->db()->execute(new DropTrigger('sums', self::orders()));
        $this->change();
        self::assertSame([], $this->logged());
        self::assertSame([], ($this->pdo()->query("SELECT 1 FROM pg_proc WHERE proname LIKE 't_orders_sums%'", PDO::FETCH_NUM) ?: null)?->fetchAll());
    }

    #[TestDox('With a condition of the rows changed; the new joined with the old; before the change, and of a column')]
    public function testStatementWhen(): void
    {
        $this->db()->execute(new CreateTrigger(
            'grown',
            self::orders(),
            static fn (Table $new, Table $old, TriggerBody $b) => $b->execute((new Rows())->from($new)
                ->from($old, $old->getInteger('id')->equals($new->getInteger('id')))
                ->insert(self::log(), ['id' => $new->getInteger('id'), 'was' => $old->getInteger('total'), 'became' => $new->getInteger('total')])),
            after: [Change::Update],
            when: static fn (Table $new): BooleanType => (new Rows())->from($new)->where($new->getInteger('total')->greater(6))->exists(),
            forStatement: true,
        ));
        $this->db()->execute(new CreateTrigger('closed', self::orders(), static fn ($new, $old, TriggerBody $b) => $b->fail('closed'), before: [Change::Insert, Change::Delete], forStatement: true));
        $this->db()->execute(new DropTrigger('closed', self::orders()));
        $this->db()->execute(Sql::statement("CREATE TRIGGER of AFTER UPDATE OF note ON t_orders FOR EACH STATEMENT INSERT INTO t_log (id, what) VALUES (0, 'note')"));
        $this->pdo()->exec('INSERT INTO t_orders (id, total) VALUES (1, 5), (2, 6)');
        $this->pdo()->exec('UPDATE t_orders SET total = total');
        self::assertSame([], $this->logged());
        $this->pdo()->exec('UPDATE t_orders SET total = total + 1');
        self::assertSame([[1, 5, 6], [2, 6, 7]], array_map(static fn (array $r): array => [$r['id'], $r['was'], $r['became']], $this->logged()));
        $this->pdo()->exec("UPDATE t_orders SET note = 'a' WHERE id = 9");
        self::assertSame([['id' => 0, 'what' => 'note', 'was' => null, 'became' => null, 'user_id' => null]], $this->logged());

        $this->db()->execute(new CreateTrigger('closed', self::orders(), static fn ($new, $old, TriggerBody $b) => $b->fail('closed'), before: [Change::Delete], forStatement: true));
        $this->assertFails(fn () => $this->db()->execute(Sql::statement('DELETE FROM t_orders WHERE FALSE')), QueryException::class, 'closed');
    }

    #[DataProvider('refusedOfStatement')]
    #[TestDox('Rows there cannot be: refused before the query')]
    public function testStatementRefused(string $sql, string $message): void
    {
        $this->assertFails(static fn () => Sql::statement($sql), SyntaxException::class, $message); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedOfStatement(): iterable
    {
        yield 'no old rows' => ['CREATE TRIGGER t AFTER INSERT ON o REFERENCING OLD TABLE AS x FOR EACH STATEMENT DELETE FROM t_log', 'no old rows'];
        yield 'before' => ['CREATE TRIGGER t BEFORE UPDATE ON o REFERENCING NEW TABLE AS x FOR EACH STATEMENT DELETE FROM t_log', 'Before a statement'];
        yield 'of a row' => ['CREATE TRIGGER t AFTER UPDATE ON o REFERENCING NEW TABLE AS x FOR EACH ROW DELETE FROM t_log', 'FOR EACH STATEMENT'];
        yield 'NEW of a statement' => ['CREATE TRIGGER t AFTER UPDATE ON o FOR EACH STATEMENT DELETE FROM t_log WHERE t_log.id = NEW.id', '"NEW"'];
    }

    #[TestDox('The same of an object')]
    public function testStatementRefusedObject(): void
    {
        $this->assertFails(fn () => $this->db()->execute(new CreateTrigger(
            't',
            self::orders(),
            static fn (Table $new, Table $old, TriggerBody $b) => $b->execute((new Rows())->from($old)->insert(self::log(), ['id' => $old->getInteger('id')])),
            after: [Change::Insert],
            forStatement: true,
        )), \InvalidArgumentException::class, 'no old rows');
    }
}
