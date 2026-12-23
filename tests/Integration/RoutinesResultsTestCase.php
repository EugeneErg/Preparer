<?php

declare(strict_types=1);

namespace Tests\Integration;

use DateTimeImmutable;
use Tests\Connection;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Ddl\CreateFunction;
use EugeneErg\Preparer\Ddl\DropFunction;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Query\DeleteQuery;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\Selection;
use EugeneErg\Preparer\Query\UpdateQuery;
use EugeneErg\Preparer\Routine\Arguments;
use EugeneErg\Preparer\Routine\Body;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\DbFunction;
use EugeneErg\Preparer\Schema\SessionVariable;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use EugeneErg\Preparer\Type\NumericType;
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
        foreach ($this->pdo === null ? [] : ['discount', 'spent', 'late', 'factorial_of', 'dice', 'kept'] as $name) {
            $this->db()->execute(new DropFunction($name, ifExists: true));
        }
    }

    #[TestDox('A value of its parameters: rounded as it says, called in the list, in WHERE and in ORDER BY, by objects and in a string')]
    public function testExpression(): void
    {
        $discount = new DbFunction('discount', ['price' => Column::decimal(12, 2), 'percent' => Column::integer()], returns: Column::decimal(12, 2), body: static fn (Arguments $a) => $a->getNumeric('price')->minus($a->getNumeric('price')->times($a->getNumeric('percent'))->divide(100)));
        $goods = $this->goods();

        foreach ([
            new CreateFunction($discount),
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
        $spent = new DbFunction('spent', ['id' => Column::integer()], returns: Column::bigInt(), body: static function (Arguments $a) use ($goods): Selection {
            $query = (new SelectQuery())->from($goods);

            return $query->where($goods->id->equals($a->id))->select(['s' => $query->sum($goods->amount)]);
        });

        foreach ([new CreateFunction($spent), Sql::statement('CREATE FUNCTION spent (u integer) RETURNS bigint RETURN (SELECT SUM(g.amount) FROM goods g WHERE g.id = u)')] as $create) {
            $this->db()->execute(new DropFunction($spent, ifExists: true));
            $this->db()->execute($create);
            self::assertSame([['a' => 13, 'b' => null]], $this->db()->fetchAll(Sql::select("SELECT {$spent}(1) AS a, {$spent}(9) AS b")));
        }
    }

    #[TestDox('Parameters of other types: a moment, a uuid, a string')]
    public function testTypes(): void
    {
        $late = new DbFunction('late', ['at' => Column::timestampTz(), 'code' => Column::uuid(), 'name' => Column::varchar(5)], returns: Column::boolean(), body: static fn (Arguments $a) => $a->getDateTime('at')->less(new DateTimeImmutable('2026-01-01T00:00:00Z'))
            ->and($a->code->equals('11111111-1111-1111-1111-111111111111'), $a->name->equals('ab')));
        $this->db()->execute(new CreateFunction($late));
        $q = static fn (string $at, string $name) => $late(new DateTimeImmutable($at), '11111111-1111-1111-1111-111111111111', $name);
        self::assertSame([['before' => true, 'zone' => false, 'case' => false]], $this->db()->fetchAll((new SelectQuery())->select([
            'before' => $q('2026-01-01T02:00:00+03:00', 'ab'),
            'zone' => $q('2025-12-31T23:30:00-03:00', 'ab'),
            'case' => $q('2025-01-01T00:00:00Z', 'AB'),
        ])));
    }

    #[TestDox('A body of variables, conditions and loops: written in PHP and in a string, the same in both')]
    public function testLoops(): void
    {
        $db = $this->db();
        $factorial = new DbFunction('factorial_of', ['n' => Column::integer()], returns: Column::bigInt(), body: static function (Arguments $a, Body $b): void {
            $n = $a->getNumeric('n');
            $b->if($n->less(0), static fn () => $b->fail($n->to(Column::text())->concat(' is negative')));
            $r = $b->variable(Column::bigInt(), 1);
            $b->while($n->greater(1), static function () use ($b, $r, $n): void {
                $b->set($r, $r->times($n));
                $b->set($n, $n->minus(1));
            });
            $b->return($r);
        });

        foreach ([
            new CreateFunction($factorial, orReplace: true),
            Sql::statement("CREATE OR REPLACE FUNCTION factorial_of (n integer) RETURNS bigint BEGIN
                DECLARE r bigint DEFAULT 1;
                IF n < 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = CONCAT(CAST(n AS text), ' is negative'); END IF;
                WHILE n > 1 DO SET r = r * n; SET n = n - 1; END WHILE;
                RETURN r;
            END"),
        ] as $create) {
            $db->execute($create);
            self::assertSame([['a' => 120, 'b' => 1]], $db->fetchAll(Sql::select("SELECT {$factorial}(5) AS a, {$factorial}(0) AS b")));

            try {
                $db->fetchAll(Sql::select("SELECT {$factorial}(-2) AS a"));
                self::fail('No error.');
            } catch (QueryException $e) {
                self::assertStringContainsString('-2 is negative', $e->getMessage());
            }
        }
    }

    #[TestDox('Rows read one by one, a turn skipped, a loop left; a parameter named as a column')]
    public function testRows(): void
    {
        $db = $this->db();
        $goods = $this->goods();
        $spent = new DbFunction('spent', ['id' => Column::integer()], returns: Column::text(), body: static function (Arguments $a, Body $b) use ($goods): void {
            $t = $b->variable(Column::text(), '');
            $rows = (new SelectQuery())->from($goods)->orderBy($goods->id)->orderBy($goods->amount)->select(['id' => $goods->id, 'twice' => $goods->amount->times(2)]);
            $b->forEach($rows, static function (NumericType $of, NumericType $twice) use ($a, $b, $t): void {
                $b->if($twice->equals(0), static fn () => $b->continue());
                $b->if($of->greater($a->getNumeric('id')), static fn () => $b->break());
                $b->set($t, $t->concat($twice->to(Column::text()), '/'));
            });
            $b->return($t);
        });

        foreach ([
            new CreateFunction($spent, orReplace: true),
            Sql::statement("CREATE OR REPLACE FUNCTION spent (id integer) RETURNS text BEGIN
                DECLARE t text DEFAULT '';
                each: FOR g AS SELECT o.id, o.amount * 2 AS twice FROM {$goods} o ORDER BY o.id, o.amount DO
                    IF g.twice = 0 THEN ITERATE each; ELSEIF g.id > id THEN LEAVE each; ELSE SET t = CONCAT(t, CAST(g.twice AS text), '/'); END IF;
                END FOR each;
                RETURN t;
            END"),
        ] as $create) {
            $db->execute($create);
            self::assertSame([['a' => '6/20/', 'b' => '6/20/4/', 'c' => '']], $db->fetchAll(Sql::select("SELECT {$spent}(1) AS a, {$spent}(9) AS b, {$spent}(0) AS c")));
        }
    }

    #[TestDox('Loops in loops: both left at once, a variable new each turn, a value of a query')]
    public function testNested(): void
    {
        $goods = $this->goods();
        $f = new DbFunction('late', ['n' => Column::integer()], returns: Column::integer(), body: static function (Arguments $a, Body $b) use ($goods): void {
            $n = $a->getNumeric('n');
            $query = (new SelectQuery())->from($goods);
            $sum = $b->variable(Column::integer(), $query->select(['m' => $query->max($goods->amount)])); // 10
            $i = $b->variable(Column::integer(), 0);
            $b->while($i->less($n), static function () use ($b, $sum, $i, $n): void {
                $b->set($i, $i->plus(1));
                $inner = $b->variable(Column::integer());
                $b->if($inner->isNull(), static fn () => $b->set($inner, 0));
                $b->while($inner->less($n), static function () use ($b, $sum, $inner): void {
                    $b->set($inner, $inner->plus(1));
                    $b->set($sum, $sum->plus(1));
                    $b->if($sum->greaterOrEquals(100), static fn () => $b->break(2));
                });
            });
            $b->return($sum);
        });
        $this->db()->execute(new CreateFunction($f));
        self::assertSame([['a' => 19, 'b' => 100]], $this->db()->fetchAll((new SelectQuery())->select(['a' => $f(3), 'b' => $f(50)])));
    }

    #[TestDox('Mistakes of a body are told where they are')]
    public function testMistakes(): void
    {
        foreach ([
            'There is no variable "m"' => 'BEGIN SET m = 1; RETURN n; END',
            'There is "n" already' => 'BEGIN DECLARE n integer; RETURN n; END',
            'There is no loop "x" around' => 'BEGIN LEAVE x; RETURN n; END',
            '"f" returns nothing' => 'BEGIN SET n = 1; END',
        ] as $message => $body) {
            try {
                $this->db()->execute(Sql::statement('CREATE FUNCTION f (n integer) RETURNS bigint ' . $body));
                self::fail($message);
            } catch (\LogicException|SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        $this->expectExceptionMessage('There is no such loop around');
        $this->db()->execute(new CreateFunction(new DbFunction('f', [], Column::integer(), static function (Arguments $a, Body $b): void {
            $b->break();
            $b->return(1);
        })));
    }

    #[TestDox('A body only one database has is its text; one not written for it is refused')]
    public function testText(): void
    {
        $factorial = new DbFunction('factorial_of', ['n' => Column::integer()], returns: Column::bigInt(), body: [
            'postgres' => 'LANGUAGE plpgsql IMMUTABLE AS $$ DECLARE r bigint := 1; BEGIN FOR i IN 1..n LOOP r := r * i; END LOOP; RETURN r; END $$',
            'mysql' => 'DETERMINISTIC BEGIN DECLARE r BIGINT DEFAULT 1; WHILE n > 1 DO SET r = r * n; SET n = n - 1; END WHILE; RETURN r; END',
        ]);
        $this->db()->execute(new CreateFunction($factorial));
        self::assertSame([['f' => 120]], $this->db()->fetchAll((new SelectQuery())->select(['f' => $factorial(5)])));
        $this->expectException(PlacementException::class);
        $this->db()->execute(new CreateFunction(new DbFunction('factorial_of', [], Column::integer(), ['oracle' => '…'])));
    }

    #[TestDox('Read back: its parameters, their types, whether it is random; a random one has to be described so')]
    public function testRead(): void
    {
        $db = $this->db();
        $random = static fn (Arguments $a) => Sql::random()->times($a->getNumeric('sides'))->floor()->to(Column::bigInt());
        $dice = new DbFunction('dice', ['sides' => Column::integer(), 'name' => Column::varchar(9)], returns: Column::bigInt(), body: $random);

        try {
            $db->execute(new CreateFunction($dice));
            self::fail('Taken as the same each time.');
        } catch (\LogicException $e) {
            self::assertStringContainsString('volatile: true', $e->getMessage());
        }

        $db->execute(new CreateFunction(new DbFunction('dice', $dice->parameters, $dice->returns, $random, volatile: true)));
        self::assertContains('dice', $db->schema()->functions());
        $read = $db->schema()->function('dice');
        self::assertNotNull($read);
        self::assertTrue($read->volatile);
        self::assertSame(['sides' => TypeKind::Integer, 'name' => TypeKind::String], array_map(static fn (Column $c) => $c->type->kind, $read->parameters));
        self::assertSame(TypeKind::Integer, $read->returns->type->kind);
        self::assertContains($db->fetchAll((new SelectQuery())->select(['x' => $read(6, 'a')]))[0]['x'], range(0, 5));
        self::assertNull($db->schema()->function('nothing'));
    }

    #[TestDox('A function replaced by one with a mistake stays as it was')]
    public function testReplacedByMistake(): void
    {
        $db = $this->db();
        $of = static fn (mixed $body): DbFunction => new DbFunction('kept', ['n' => Column::integer()], Column::integer(), $body);
        $db->execute(new CreateFunction($of(static fn ($a) => $a->n->plus(1)), orReplace: true));

        try {
            $db->execute(new CreateFunction($of(['postgres' => 'RETURN (((', 'mysql' => 'DETERMINISTIC RETURN (((']), orReplace: true));
            self::fail('It has a mistake.');
        } catch (QueryException) {
        }

        $kept = $of(null);
        $value = static fn (): mixed => $db->fetchValue(Sql::select("SELECT {$kept}(1) AS x"));
        self::assertSame(2, $value());
        $db->execute(new CreateFunction($of(static fn ($a) => $a->n->plus(10)), orReplace: true));
        self::assertSame(11, $value());
        self::assertSame([], array_values(array_filter($db->schema()->functions(), static fn (string $n): bool => str_contains($n, 'preparer'))));
        $db->execute(new DropFunction($kept));
    }

    #[TestDox('A function that changes data, with a variable of the connection: by objects and in a string')]
    public function testChanges(): void
    {
        $db = $this->db();
        $user = new SessionVariable('app.user_id', Column::integer());
        $log = new Table('goods', columns: ['id' => Column::integer(), 'amount' => Column::integer()]);
        $kept = new DbFunction('kept', ['n' => Column::integer()], Column::integer(), static function (Arguments $a, Body $b) use ($log, $user): void {
            $b->execute((new InsertQuery($log))->set(['id' => $a->getNumeric('n'), 'amount' => $user()]));
            $b->execute((new UpdateQuery($log))->set(['amount' => $log->amount->plus(1)])->where($log->id->equals($a->getNumeric('n'))));
            $b->execute((new DeleteQuery($log))->where($log->id->less($a->getNumeric('n'))));
            $b->return($a->getNumeric('n'));
        }, volatile: true);

        foreach ([
            new CreateFunction($kept, orReplace: true),
            Sql::statement("CREATE OR REPLACE FUNCTION kept (n integer) RETURNS integer BEGIN
                INSERT INTO goods (id, amount) VALUES (n, {$user});
                UPDATE goods SET amount = goods.amount + 1 WHERE goods.id = n;
                DELETE FROM goods WHERE goods.id < n;
                RETURN n;
            END"),
        ] as $i => $create) {
            $db->execute($create);
            $db->execute($user->set(40 + $i));
            self::assertSame(100 + $i, $db->fetchValue((new SelectQuery())->select(['x' => $kept(100 + $i)])));
            self::assertSame([['id' => 100 + $i, 'amount' => 41 + $i]], $db->fetchAll(Sql::select('SELECT id, amount FROM goods')));
        }

        // told where it is described
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('changes data: describe it so');
        $db->execute(new CreateFunction(new DbFunction('kept', [], Column::integer(), static function (Arguments $a, Body $b) use ($log): void {
            $b->execute(new DeleteQuery($log));
            $b->return(1);
        })));
    }

    #[TestDox('Variables of the connection keep their types; NULL before they are set, and an empty text')]
    public function testSessionVariables(): void
    {
        $db = $this->db();

        foreach ([
            'number' => [Column::integer(), 5], 'money' => [Column::decimal(12, 2), '2.50'], 'double' => [Column::double(), 1.25],
            'text' => [Column::text(), "Ёж 'x'"], 'no' => [Column::boolean(), false],
            'at' => [Column::timestamp(), new DateTimeImmutable('2026-01-02 03:04:05.123456')], 'day' => [Column::date(), new DateTimeImmutable('2026-01-02')],
        ] as $name => [$type, $value]) {
            $variable = new SessionVariable('app.' . $name, $type);
            $read = static fn (): mixed => $db->fetchValue((new SelectQuery())->select(['x' => $variable()]));
            $db->execute($variable->set(null));
            self::assertNull($read(), $name);
            $db->execute($variable->set($value));
            self::assertEquals($value, $read(), $name);
        }

        $text = new SessionVariable('app.text', Column::text());
        $db->execute($text->set(''));
        self::assertNull($db->fetchValue(Sql::select("SELECT {$text} AS x")));

        $user = new SessionVariable('app.number', Column::integer());
        $db->execute(Sql::statement("SET {$user} = :id + 1", ['id' => 2]));
        self::assertSame([['id' => 3, 'next' => 4]], $db->fetchAll(Sql::select("SELECT g.id, {$user} + 1 AS next FROM goods g WHERE g.id = {$user}")));

        foreach ([static fn () => $user->set('abc'), static fn () => $user->set(true), static fn () => new SessionVariable('user', Column::integer()), static fn () => new SessionVariable('app.x', Column::json())] as $wrong) {
            try {
                $wrong();
                self::fail('It is refused.');
            } catch (\InvalidArgumentException) {
            }
        }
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
            'is described without its body' => $f,
            'no argument "m": it has n' => new DbFunction('g', $f->parameters, $f->returns, static fn (Arguments $a) => $a->m),
            'The argument "n" is integer' => new DbFunction('g', $f->parameters, $f->returns, static fn (Arguments $a) => $a->getString('n')),
        ] as $message => $function) {
            try {
                $this->db()->compile(new CreateFunction($function));
                self::fail($message);
            } catch (\LogicException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        foreach ([
            'There is no cuont(…) of 1 values here' => 'SELECT cuont(id) AS a FROM goods',
            'f(n) takes 1 values, 0 given' => "SELECT {$f}() AS a",
            'Only a DbFunction is called' => "SELECT {$goods}(1) AS a",
            '"id" is a parameter and a column' => "CREATE FUNCTION g (id integer) RETURNS bigint RETURN (SELECT SUM(g.amount) FROM {$goods} g WHERE g.id = id)",
            'says its name and types itself' => "CREATE FUNCTION {$f} RETURN n",
            'CREATE FUNCTION f (a integer) RETURNS bigint' => 'CREATE FUNCTION g RETURN 1',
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
