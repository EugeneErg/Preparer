<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\CreateTrigger;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Enum\Change;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Query\Listen;
use EugeneErg\Preparer\Query\Notify;
use EugeneErg\Preparer\Query\Unlisten;
use EugeneErg\Preparer\Routine\Row;
use EugeneErg\Preparer\Routine\TriggerBody;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Tests\Connection;

/** Messages between connections (docs/notify.md). Skipped unless PREPARER_PG_DSN is set. */
final class PostgresNotifyTest extends TestCase
{
    private ?Connection $one = null;

    private ?Connection $two = null;

    private ?PDO $ear = null;

    protected function setUp(): void
    {
        $dsn = getenv('PREPARER_PG_DSN');

        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('No database configured for ' . self::class . '.');
        }

        $this->ear = new PDO($dsn);
        [$this->one, $this->two] = [new Connection(new PDO($dsn)), new Connection($this->ear)];
    }

    #[TestDox('It comes to one who listens, at COMMIT and not after ROLLBACK, till UNLISTEN; of an object and of a string')]
    public function testMessages(): void
    {
        $this->two()->execute(new Listen('orders.paid'));
        $this->two()->execute(Sql::statement('LISTEN other'));
        $this->one()->execute(new Notify('orders.paid', "it's 5 \\ пять"));
        self::assertSame([['orders.paid', "it's 5 \\ пять"]], $this->heard());

        $this->one()->execute(Sql::statement('NOTIFY "orders.paid", :id', ['id' => '6']));
        $this->one()->execute(Sql::statement('NOTIFY other'));
        $this->one()->execute(new Notify('Other', 'another channel'));
        self::assertSame([['orders.paid', '6'], ['other', '']], $this->heard());

        $this->one()->begin();
        $this->one()->execute(new Notify('other', 'a'));
        self::assertSame([], $this->heard());
        $this->one()->rollBack();
        self::assertSame([], $this->heard());

        $this->two()->execute(new Unlisten('other'));
        $this->one()->execute(new Notify('other'));
        $this->one()->execute(new Notify('orders.paid'));
        self::assertSame([['orders.paid', '']], $this->heard());
        $this->two()->execute(Sql::statement('UNLISTEN *'));
        $this->one()->execute(new Notify('orders.paid'));
        self::assertSame([], $this->heard());
    }

    #[TestDox('A trigger sends it, with what is in the row')]
    public function testTrigger(): void
    {
        $table = new Table('n_rows', columns: ['id' => Column::integer()->primaryKey(), 'note' => Column::text()]);
        $this->one()->execute(new DropTable([$table], ifExists: true));
        $this->one()->execute(new CreateTable($table));
        $this->two()->execute(new Listen('rows'));

        try {
            $this->one()->execute(new CreateTrigger('told', $table, static fn (Row $new, Row $old, TriggerBody $body) => $body->notify('rows', $new->note), after: [Change::Insert]));
            $this->one()->execute((new Rows())->insert($table, ['id' => 1, 'note' => 'a']));
            self::assertSame([['rows', 'a']], $this->heard());
            $this->one()->execute(Sql::statement("CREATE OR REPLACE TRIGGER told AFTER INSERT ON {$table} FOR EACH ROW BEGIN NOTIFY rows, CONCAT('new ', NEW.note); END"));
            $this->one()->execute((new Rows())->insert($table, ['id' => 2, 'note' => 'b']));
            self::assertSame([['rows', 'new b']], $this->heard());
        } finally {
            $this->one()->execute(new DropTable([$table]));
        }
    }

    #[TestDox('MySQL has none; LISTEN * is not a channel')]
    public function testRefused(): void
    {
        foreach ([new Notify('a'), new Listen('a'), new Unlisten()] as $statement) {
            try {
                (new MySqlCompiler())->compile($statement);
                self::fail('It has not failed.');
            } catch (PlacementException $e) {
                self::assertStringContainsString('docs/notify.md', $e->getMessage());
            }
        }

        $this->expectException(SyntaxException::class);
        Sql::statement('LISTEN *');
    }

    /** @return list<array{mixed, mixed}> channel and message */
    private function heard(): array
    {
        $heard = [];

        while (is_array($m = $this->ear?->pgsqlGetNotify(PDO::FETCH_ASSOC, 200))) {
            $heard[] = [$m['message'] ?? null, $m['payload'] ?? ''];
        }

        return $heard;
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
