<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Ddl\AnalyzeTable;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Query\DeleteQuery;
use EugeneErg\Preparer\Query\Explain;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Secret;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Tests\Connection;

/** The plan of a query (docs/explain.md). */
abstract class ExplainResultsTestCase extends TestCase
{
    private ?Connection $db = null;

    abstract protected static function dsn(): string;

    protected function setUp(): void
    {
        $dsn = getenv(static::dsn());

        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $this->db = new Connection(new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        $this->db->execute(new DropTable([self::orders()], ifExists: true));
        $this->db->execute(new CreateTable(self::orders()));
        $this->db->execute(Sql::statement("INSERT INTO e_orders (id, note) VALUES (1, 'a'), (2, 'b'), (3, 'c')"));
    }

    protected function tearDown(): void
    {
        $this->db?->execute(new DropTable([self::orders()], ifExists: true));
    }

    #[TestDox('A query is explained and not run; analyzed, it is; one text either way, of an object and of a string')]
    public function testSelect(): void
    {
        $orders = self::orders();
        $query = new SelectQuery(['id' => $orders->id], (new Rows())->from($orders)->where($orders->id->greater(1)));
        $plan = $this->plan(new Explain($query));
        self::assertStringContainsStringIgnoringCase('cost=', $plan);
        self::assertStringNotContainsString('actual time', $plan);
        self::assertSame($plan, $this->plan(Sql::statement('EXPLAIN SELECT id FROM e_orders WHERE id > 1')));
        self::assertStringContainsString('actual time', $this->plan(new Explain($query, analyze: true)));
        self::assertStringContainsString('actual time', $this->plan(Sql::statement('EXPLAIN ANALYZE SELECT id FROM e_orders WHERE id > 1')));
        self::assertStringContainsString('e_orders', $this->plan(Sql::statement('EXPLAIN WITH a AS (FROM e_orders) INSERT INTO e_orders (id, note) SELECT a.id + 10, a.note FROM a')));
        self::assertSame(3, $this->left());
    }

    #[TestDox('A change is explained and not made; analyzed, it is made in PostgreSQL and refused in MySQL')]
    public function testChange(): void
    {
        $orders = self::orders();
        $delete = (new Rows())->from($orders)->where($orders->id->equals(1))->delete($orders);
        self::assertInstanceOf(DeleteQuery::class, $delete);
        self::assertStringContainsStringIgnoringCase('delete', $this->plan(new Explain($delete)));
        self::assertSame(3, $this->left());

        if ($this->db()->family() === 'postgres') {
            self::assertStringContainsString('actual time', $this->plan(new Explain($delete, analyze: true)));
            self::assertSame(2, $this->left());

            return;
        }

        foreach ([new Explain($delete, analyze: true), new Explain($delete->returning(['id' => $orders->id])), Sql::statement('EXPLAIN DELETE FROM e_orders WHERE id = 1 RETURNING id')] as $refused) {
            try {
                $this->plan($refused);
                self::fail('It has not failed.');
            } catch (PlacementException $e) {
                self::assertStringContainsString('docs/explain.md', $e->getMessage());
            }
        }

        self::assertSame(3, $this->left());
    }

    #[TestDox('A secret is not seen in the plan')]
    public function testSecret(): void
    {
        foreach (["hid'den", 'hid\\den"', "hid\nden", 'hid/ключ\\'] as $secret) {
            $plan = $this->plan(Sql::statement('EXPLAIN UPDATE e_orders SET note = :new WHERE note = :old', ['new' => 'x', 'old' => Secret::of($secret)]));
            self::assertStringContainsString("'***'", $plan);
            self::assertStringNotContainsString('hid', $plan);
        }
    }

    #[TestDox('ANALYZE: the database knows of the rows that have come; a table that is not there is an error')]
    public function testAnalyze(): void
    {
        $this->db()->execute(new AnalyzeTable(self::orders()));
        $this->db()->execute(Sql::statement('INSERT INTO e_orders (id, note) SELECT a.id * 1000 + b.id * 100 + c.id * 10 + d.id + 10, a.note FROM e_orders a CROSS JOIN e_orders b CROSS JOIN e_orders c CROSS JOIN e_orders d'));
        $this->db()->execute(Sql::statement('ANALYZE e_orders'));
        self::assertMatchesRegularExpression('/rows=84\b/', $this->plan(Sql::statement('EXPLAIN SELECT id, note FROM e_orders')));

        try {
            $this->db()->execute(new AnalyzeTable([self::orders(), new Table('e_nope')]));
            self::fail('It has not failed.');
        } catch (QueryException $e) {
            self::assertStringContainsString('e_nope', $e->getMessage());
            self::assertContains($e->sqlState(), ['42P01', '42S02']);
        }
    }

    #[TestDox('Only a query has a plan')]
    public function testOfAQuery(): void
    {
        $this->expectException(SyntaxException::class);
        Sql::statement('EXPLAIN DROP TABLE e_orders');
    }

    private function plan(\EugeneErg\Preparer\Query\Statement $explain): string
    {
        $rows = $this->db()->fetchAll($explain);
        self::assertSame([[Explain::PLAN]], array_map(array_keys(...), $rows));
        $plan = $rows[0][Explain::PLAN] ?? null;
        self::assertIsString($plan);

        return $plan;
    }

    private function left(): mixed
    {
        return $this->db()->fetchAll(Sql::select('SELECT COUNT(*) AS n FROM e_orders'))[0]['n'];
    }

    /** @return Table<array{id: Column<\EugeneErg\Preparer\Type\NumericType>, note: Column<\EugeneErg\Preparer\Type\StringType>}> */
    private static function orders(): Table
    {
        return new Table('e_orders', columns: ['id' => Column::integer()->primaryKey(), 'note' => Column::varchar(20)]);
    }

    private function db(): Connection
    {
        return $this->db ?? throw new \LogicException('No connection.');
    }
}
