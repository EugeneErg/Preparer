<?php

declare(strict_types=1);

namespace Tests\Integration;

use DateTimeImmutable;
use EugeneErg\Preparer\Database\Connection;
use EugeneErg\Preparer\Ddl\CreateFunction;
use EugeneErg\Preparer\Ddl\DropFunction;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\DbFunction;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use EugeneErg\Preparer\Type\DateTimeType;
use EugeneErg\Preparer\Type\NumericType;
use EugeneErg\Preparer\Type\StringType;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** Functions of the database: described, made, called, read back — the same in both (docs/routines.md). */
abstract class RoutinesResultsTestCase extends TestCase
{
    private ?PDO $pdo = null;

    abstract protected static function connect(): ?PDO;

    abstract protected static function prepare(PDO $pdo): void;

    protected function setUp(): void
    {
        $this->pdo = static::connect();

        if ($this->pdo === null) {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        static::prepare($this->pdo);

        foreach (['DROP TABLE IF EXISTS goods', 'CREATE TABLE goods (id int, amount int)', 'INSERT INTO goods VALUES (1, 3), (2, 0), (3, 2), (1, 10)'] as $sql) {
            $this->pdo->exec($sql);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->pdo === null ? [] : ['discount', 'spent', 'late', 'factorial_of', 'dice'] as $name) {
            $this->db()->execute(new DropFunction($name, ifExists: true));
        }
    }

    #[TestDox('A value of its parameters: rounded as it says, called in the list, in WHERE and in ORDER BY, by objects and in a string')]
    public function testExpression(): void
    {
        $discount = new DbFunction('discount', ['price' => Column::decimal(12, 2), 'percent' => Column::integer()], returns: Column::decimal(12, 2));
        $goods = $this->goods();

        foreach ([
            new CreateFunction($discount, static fn (NumericType $price, NumericType $percent) => $price->minus($price->times($percent)->divide(100))),
            Sql::statement("CREATE OR REPLACE FUNCTION {$discount} RETURN price - price * percent / 100"),
            Sql::statement('CREATE OR REPLACE FUNCTION discount (price numeric(12, 2), percent integer) RETURNS numeric(12, 2) RETURN price - price * percent / 100'),
        ] as $create) {
            $this->db()->execute($create);
            self::assertSame([['a' => '185.99', 'b' => '2.70']], $this->db()->fetchAll((new SelectQuery())->from($goods)
                ->where($goods->amount->equals(3))->select(['a' => $discount(199.99, 7), 'b' => $discount($goods->amount, 10)])));
        }

        self::assertSame(
            [['id' => 1, 'h' => '5.00'], ['id' => 1, 'h' => '1.50']],
            $this->db()->fetchAll(Sql::select("SELECT g.id, {$discount}(g.amount, 50) AS h FROM {$goods} g WHERE {$discount}(g.amount, 50) > 1 ORDER BY {$discount}(g.amount, 50) DESC")),
        );
        self::assertNull($this->db()->fetchAll(Sql::select("SELECT {$discount}(NULL, 50) AS h"))[0]['h']);
    }

    #[TestDox('A value read from tables, its parameter named as a column')]
    public function testQuery(): void
    {
        $goods = $this->goods();
        $spent = new DbFunction('spent', ['id' => Column::integer()], returns: Column::bigInt());
        $body = static function (NumericType $id) use ($goods): SelectQuery {
            $query = (new SelectQuery())->from($goods);

            return $query->where($goods->id->equals($id))->select(['s' => $query->sum($goods->amount)]);
        };

        foreach ([new CreateFunction($spent, $body), Sql::statement('CREATE FUNCTION spent (u integer) RETURNS bigint RETURN (SELECT SUM(g.amount) FROM goods g WHERE g.id = u)')] as $create) {
            $this->db()->execute(new DropFunction($spent, ifExists: true));
            $this->db()->execute($create);
            self::assertSame([['a' => 13, 'b' => null]], $this->db()->fetchAll(Sql::select("SELECT {$spent}(1) AS a, {$spent}(9) AS b")));
        }
    }

    #[TestDox('Parameters of other types: a moment, a uuid, a string')]
    public function testTypes(): void
    {
        $late = new DbFunction('late', ['at' => Column::timestampTz(), 'code' => Column::uuid(), 'name' => Column::varchar(5)], returns: Column::boolean());
        $this->db()->execute(new CreateFunction($late, static fn (DateTimeType $at, StringType $code, StringType $name) => $at->less(new DateTimeImmutable('2026-01-01T00:00:00Z'))
            ->and($code->equals('11111111-1111-1111-1111-111111111111'), $name->equals('ab'))));
        $q = static fn (string $at, string $name) => $late(new DateTimeImmutable($at), '11111111-1111-1111-1111-111111111111', $name);
        self::assertSame([['before' => true, 'zone' => false, 'case' => false]], $this->db()->fetchAll((new SelectQuery())->select([
            'before' => $q('2026-01-01T02:00:00+03:00', 'ab'),
            'zone' => $q('2025-12-31T23:30:00-03:00', 'ab'),
            'case' => $q('2025-01-01T00:00:00Z', 'AB'),
        ])));
    }

    #[TestDox('A body of loops is the text of each database; one not written for it is refused')]
    public function testText(): void
    {
        $factorial = new DbFunction('factorial_of', ['n' => Column::integer()], returns: Column::bigInt());
        $this->db()->execute(new CreateFunction($factorial, [
            'postgres' => 'LANGUAGE plpgsql IMMUTABLE AS $$ DECLARE r bigint := 1; BEGIN FOR i IN 1..n LOOP r := r * i; END LOOP; RETURN r; END $$',
            'mysql' => 'DETERMINISTIC BEGIN DECLARE r BIGINT DEFAULT 1; WHILE n > 1 DO SET r = r * n; SET n = n - 1; END WHILE; RETURN r; END',
        ]));
        self::assertSame([['f' => 120]], $this->db()->fetchAll((new SelectQuery())->select(['f' => $factorial(5)])));
        $this->expectException(PlacementException::class);
        $this->db()->execute(new CreateFunction($factorial, ['oracle' => '…']));
    }

    #[TestDox('Read back: its parameters, their types, whether it is random; a random one has to be described so')]
    public function testRead(): void
    {
        $db = $this->db();
        $dice = new DbFunction('dice', ['sides' => Column::integer(), 'name' => Column::varchar(9)], returns: Column::bigInt());
        $random = static fn (NumericType $sides) => Sql::random()->times($sides)->floor()->to(Column::bigInt());

        try {
            $db->execute(new CreateFunction($dice, $random));
            self::fail('Taken as the same each time.');
        } catch (\LogicException $e) {
            self::assertStringContainsString('volatile: true', $e->getMessage());
        }

        $db->execute(new CreateFunction(new DbFunction('dice', $dice->parameters, $dice->returns, volatile: true), $random));
        self::assertContains('dice', $db->schema()->functions());
        $read = $db->schema()->function('dice');
        self::assertNotNull($read);
        self::assertTrue($read->volatile);
        self::assertSame(['sides' => TypeKind::Integer, 'name' => TypeKind::String], array_map(static fn (Column $c) => $c->type->kind, $read->parameters));
        self::assertSame(TypeKind::Integer, $read->returns->type->kind);
        self::assertContains($db->fetchAll((new SelectQuery())->select(['x' => $read(6, 'a')]))[0]['x'], range(0, 5));
        self::assertNull($db->schema()->function('nothing'));
    }

    #[TestDox('Refused in PHP: a number of values, a type that does not fit, a name nobody described, a parameter that is a column too')]
    public function testRefused(): void
    {
        $f = new DbFunction('f', ['n' => Column::integer()], returns: Column::integer());
        $goods = $this->goods();

        foreach ([
            'f(n) takes 1 values, 2 given' => static fn () => $f(1, 2),
            '"n" of f() is integer, numeric given' => static fn () => $f(1.5),
            '"n" of f() is integer, string given' => static fn () => $f('5'),
        ] as $message => $call) {
            try {
                $call();
                self::fail($message);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        foreach ([
            'There is no cuont(…) of 1 values here' => 'SELECT cuont(id) AS a FROM goods',
            'f(n) takes 1 values, 0 given' => "SELECT {$f}() AS a",
            'Only a DbFunction is called' => "SELECT {$goods}(1) AS a",
            '"id" is a parameter and a column' => "CREATE FUNCTION g (id integer) RETURNS bigint RETURN (SELECT SUM(g.amount) FROM {$goods} g WHERE g.id = id)",
            'The parameter "a" is given twice' => 'CREATE FUNCTION g (a integer, a integer) RETURNS integer RETURN a',
        ] as $message => $sql) {
            try {
                Sql::statement($sql); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
                self::fail($message);
            } catch (SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    /** @return Table<array{id: Column<NumericType>, amount: Column<NumericType>}> */
    private function goods(): Table
    {
        return new Table('goods', columns: ['id' => Column::integer(), 'amount' => Column::integer()]);
    }

    private function db(): Connection
    {
        return new Connection($this->pdo ?? throw new \LogicException('No connection.'));
    }
}
