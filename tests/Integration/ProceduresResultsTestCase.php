<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Schema\DbFunction;
use EugeneErg\Preparer\Enum\Change;
use EugeneErg\Preparer\Ddl\DropFunction;
use EugeneErg\Preparer\Ddl\CreateTrigger;
use EugeneErg\Preparer\Ddl\CreateFunction;
use DateInterval;
use DateTimeImmutable;
use EugeneErg\Preparer\Ddl\CreateProcedure;
use EugeneErg\Preparer\Ddl\DropProcedure;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Query\UpdateQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\DbProcedure;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use EugeneErg\Preparer\Type\NumericType;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Tests\Connection;

/** Procedures of the database: described, made, called, read back — the same in both (docs/routines.md). */
abstract class ProceduresResultsTestCase extends TestCase
{
    private const NAMES = ['pay', 'twice', 'kept', 'given', 'nothing_out'];

    private ?PDO $pdo = null;

    abstract protected static function connect(): ?PDO;

    protected function setUp(): void
    {
        $this->pdo = static::connect();

        if ($this->pdo === null) {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->drop();

        foreach (['DROP TABLE IF EXISTS accounts', 'CREATE TABLE accounts (id int, rest numeric(10, 2))', 'INSERT INTO accounts VALUES (5, 120), (6, 7)'] as $sql) {
            $this->pdo->exec($sql);
        }
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null) {
            $this->pdo->exec('DROP TABLE IF EXISTS accounts');
            $this->drop();
        }
    }

    #[TestDox('Changes data and gives a value back: written in PHP and in a string, called by the object and in a string')]
    public function testPay(): void
    {
        $db = $this->db();
        $accounts = $this->accounts();
        $pay = new DbProcedure('pay', in: ['id' => Column::integer(), 'amount' => Column::decimal(10, 2)], out: ['rest' => Column::decimal(10, 2)], body: static function ($a, $b) use ($accounts): void {
            $b->execute((new UpdateQuery($accounts))->set(['rest' => $accounts->rest->minus($a->amount)])->where($accounts->id->equals($a->id)));
            $b->set($a->rest, new SelectQuery(['r' => $accounts->rest], (new Rows())->from($accounts)->where($accounts->id->equals($a->id))));
            $b->if($a->rest->less(0), static fn () => $b->fail('Not enough'));
        });

        foreach ([
            new CreateProcedure($pay),
            Sql::statement("CREATE OR REPLACE PROCEDURE pay (IN id integer, IN amount numeric(10, 2), OUT rest numeric(10, 2)) BEGIN
                UPDATE accounts SET rest = accounts.rest - amount WHERE accounts.id = id;
                SET rest = (SELECT a.rest FROM accounts a WHERE a.id = id);
                IF rest < 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Not enough'; END IF;
            END"),
        ] as $i => $create) {
            $db->execute($create);
            self::assertSame(['rest' => $i === 0 ? '89.50' : '59.00'], $db->fetchOne($pay(5, 30.5)));

            // nothing of it is left
            try {
                $db->fetchOne($pay(6, 100));
                self::fail('No error.');
            } catch (QueryException $e) {
                self::assertStringContainsString('Not enough', $e->getMessage());
            }

            self::assertSame('7.00', $db->fetchValue(Sql::select('SELECT rest FROM accounts WHERE id = 6')));
        }

        self::assertSame(['rest' => null], $db->fetchOne($pay(99, 1)));
        self::assertSame(['rest' => '58.00'], $db->transaction(static fn (Connection $db): ?array => $db->fetchOne($pay(5, 1))));
        self::assertSame([['rest' => '57.50']], $db->fetchAll(Sql::statement("CALL {$pay}(:id, 0.5)", ['id' => 5])));
        self::assertSame(['rest' => '55.50'], $db->fetchOne(Sql::statement("CALL {$pay}(:id, :amount)"), ['id' => 5, 'amount' => 2]));
    }

    #[TestDox('Given and given back; the parameters in the order of the database')]
    public function testInOut(): void
    {
        $db = $this->db();
        $twice = new DbProcedure('twice', in: ['n' => Column::integer(), 'factor' => Column::integer()], out: ['text' => Column::text(), 'n' => Column::integer(), 'never' => Column::integer()], body: static function ($a, $b): void {
            $b->set($a->n, $a->n->times($a->factor));
            $b->set($a->text, $a->text->isNull()->toString()->concat(' ', $a->n->toString()));
        }, order: ['text', 'n', 'factor', 'never']);

        foreach ([
            new CreateProcedure($twice),
            Sql::statement("CREATE OR REPLACE PROCEDURE twice (OUT text text, INOUT n integer, factor integer, OUT never integer) BEGIN
                SET n = n * factor; SET text = CONCAT(CAST(text IS NULL AS text), ' ', CAST(n AS text));
            END"),
        ] as $create) {
            $db->execute($create);
            $db->fetchOne($twice(100, 100)); // nothing of the call before is seen
            self::assertSame(['text' => 'true 10', 'n' => 10, 'never' => null], $db->fetchOne($twice(5, 2)));
        }

        self::assertSame(['twice'], $db->schema()->procedures());
        $read = $db->schema()->procedure('twice');
        self::assertNotNull($read);
        self::assertSame(['text', 'n', 'factor', 'never'], $read->order);
        self::assertSame([['n', 'factor'], ['text', 'n', 'never']], [array_keys($read->in), array_keys($read->out)]);
        self::assertSame(TypeKind::Integer, $read->in['n']->type->kind);
        self::assertSame(['text' => 'true 21', 'n' => 21, 'never' => null], $db->fetchOne($read(7, 3)));
        self::assertNull($db->schema()->procedure('nothing'));
    }

    #[TestDox('Called by a function and by a procedure: what it gives back is read on, by objects and in a string')]
    public function testCalledInside(): void
    {
        $db = $this->db();
        $accounts = $this->accounts();
        $pay = new DbProcedure('pay', in: ['id' => Column::integer(), 'amount' => Column::decimal(10, 2)], out: ['rest' => Column::decimal(10, 2), 'amount' => Column::decimal(10, 2)], body: static function ($args, $body) use ($accounts): void {
            $body->execute((new UpdateQuery($accounts))->set(['rest' => $accounts->rest->minus($args->amount)])->where($accounts->id->equals($args->id)));
            $body->set($args->rest, new SelectQuery(['r' => $accounts->rest], (new Rows())->from($accounts)->where($accounts->id->equals($args->id))));
            $body->set($args->amount, $args->amount->times(2));
        });
        $db->execute(new CreateProcedure($pay));
        $of = static fn (?\Closure $body): DbFunction => new DbFunction('paid', ['id' => Column::integer()], Column::text(), $body, volatile: true);
        $paid = $of(null);

        foreach ([
            new CreateFunction($of(static function ($args, $body) use ($pay, $accounts): void {
                $biggest = (new Rows())->from($accounts);
                $left = $body->call($pay(new SelectQuery(['id' => $biggest->max($accounts->id)], $biggest), $args->getNumeric('id')->minus(4)));
                $again = $body->call($pay($args->id, 10));
                $body->return($left->rest->toString()->concat(' ', $again->rest->toString(), ' ', $again->amount->toString()));
            }), orReplace: true),
            Sql::statement("CREATE OR REPLACE FUNCTION paid (id integer) RETURNS text BEGIN
                DECLARE one numeric(10, 2); DECLARE two numeric(10, 2) DEFAULT id - 4; DECLARE three numeric(10, 2) DEFAULT 10; DECLARE four numeric(10, 2);
                CALL {$pay}((SELECT MAX(a.id) FROM accounts a), two, one);
                CALL {$pay}(id, three, four);
                RETURN CONCAT(CAST(one AS text), ' ', CAST(four AS text), ' ', CAST(three AS text));
            END"),
        ] as $i => $create) {
            $db->execute($create);
            self::assertSame($i === 0 ? '6.00 110.00 20.00' : '5.00 100.00 20.00', $db->fetchValue(new SelectQuery(['x' => $paid(5)])));
        }

        // by a procedure, in a loop: a value of each turn
        $kept = new DbProcedure('kept', out: ['total' => Column::decimal(10, 2)], body: static function ($args, $body) use ($pay, $accounts): void {
            $body->set($args->total, 0);
            $body->forEach(new SelectQuery(['id' => $accounts->id], (new Rows())->from($accounts)->orderBy($accounts->id)), static function (NumericType $id) use ($args, $body, $pay): void {
                $left = $body->call($pay($id, 1));
                $body->set($args->total, $args->total->plus($left->rest));
            });
        });
        $db->execute(new CreateProcedure($kept));
        self::assertSame(['total' => '103.00'], $db->fetchOne($kept())); // 99 and 4
        $db->execute(Sql::statement("CREATE OR REPLACE PROCEDURE kept (OUT total numeric(10, 2)) BEGIN DECLARE one numeric(10, 2) DEFAULT 1; CALL {$pay}(6, one, total); END"));
        self::assertSame(['total' => '3.00'], $db->fetchOne($kept()));

        // told where it is described
        try {
            $db->execute(new CreateFunction(new DbFunction('paid', [], Column::integer(), static function ($args, $body) use ($pay): void {
                $body->call($pay(1, 1));
                $body->return(1);
            })));
            self::fail('Taken as one that changes nothing.');
        } catch (\LogicException $e) {
            self::assertStringContainsString('calls a procedure: describe it so', $e->getMessage());
        }
    }

    #[TestDox('Called by a trigger, with the new row: a column of it takes what is given back')]
    public function testCalledByTrigger(): void
    {
        $db = $this->db();
        $accounts = $this->accounts();
        $twice = new DbProcedure('twice', in: ['n' => Column::decimal(10, 2)], out: ['m' => Column::decimal(10, 2)], body: static fn ($args, $body) => $body->set($args->m, $args->n->times(2)));
        $db->execute(new CreateProcedure($twice));

        foreach ([
            new CreateTrigger('doubled', $accounts, static fn ($new, $old, $body) => $body->set($new->rest, $body->call($twice($new->rest))->m), before: [Change::Insert]),
            Sql::statement("CREATE OR REPLACE TRIGGER doubled BEFORE INSERT ON {$accounts} FOR EACH ROW CALL {$twice}(NEW.rest, NEW.rest)"),
        ] as $i => $create) {
            $db->execute($create);
            $db->execute((new InsertQuery($accounts))->set(['id' => 10 + $i, 'rest' => 4]));
            self::assertSame('8.00', $db->fetchValue(Sql::select('SELECT rest FROM accounts WHERE id = :id', ['id' => 10 + $i])));
        }
    }

    #[TestDox('Values of types written by a query pass through a variable; mistakes of CALL inside are told')]
    public function testInsideTypes(): void
    {
        $db = $this->db();
        $list = Column::array(Column::duration());
        $given = new DbProcedure('given', in: ['a' => $list], out: ['b' => $list], body: static fn ($args, $body) => $body->set($args->b, $args->a));
        $kept = new DbProcedure('kept', out: ['c' => $list], body: static fn ($args, $body) => $body->set($args->c, $body->call($given([new DateInterval('PT1M')]))->b));
        $db->execute(new CreateProcedure($given));
        $db->execute(new CreateProcedure($kept));
        self::assertEquals(['c' => [new DateInterval('PT1M')]], $db->fetchOne($kept()));

        foreach ([
            'a variable for OUT: given(a, OUT b), 1 given' => "CREATE PROCEDURE q (IN n integer) BEGIN CALL {$given}(n); END",
            '"b" is given back: a variable stands there' => "CREATE PROCEDURE q (IN n integer) BEGIN CALL {$given}(NULL, 5); END",
            'CALL is of a procedure' => "CREATE PROCEDURE q (IN n integer) BEGIN CALL {$this->accounts()}(1); END",
        ] as $message => $sql) {
            try {
                Sql::statement($sql); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
                self::fail($message);
            } catch (SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    #[TestDox('Without anything given back, and without parameters')]
    public function testNothingOut(): void
    {
        $db = $this->db();
        $accounts = $this->accounts();
        $add = new DbProcedure('nothing_out', body: static function ($a, $b) use ($accounts): void {
            $b->execute((new InsertQuery($accounts))->set(['id' => 7, 'rest' => 1]));
        });

        foreach ([new CreateProcedure($add), Sql::statement('CREATE OR REPLACE PROCEDURE nothing_out () INSERT INTO accounts (id, rest) VALUES (7, 1)')] as $i => $create) {
            $db->execute($create);
            self::assertNull($db->fetchOne($add()));
            self::assertSame(0, $db->execute(Sql::statement("CALL {$add}()")));
            self::assertSame(2 * $i + 2, $db->fetchValue(Sql::select('SELECT COUNT(*) AS n FROM accounts WHERE id = 7')));
        }

        self::assertSame([], $db->schema()->procedure('nothing_out')?->order);
        $db->execute(Sql::statement("DROP PROCEDURE {$add}"));
        $db->execute(Sql::statement('DROP PROCEDURE IF EXISTS nothing_out'));
        self::assertSame([], $db->schema()->procedures());
    }

    #[TestDox('A value of each type comes back as it was given')]
    public function testTypes(): void
    {
        $db = $this->db();

        foreach ([
            [Column::bigInt(), 5], [Column::decimal(12, 2), '2.50'], [Column::double(), 1.25], [Column::text(), "Ёж 'x'"], [Column::boolean(), false],
            [Column::timestamp(), new DateTimeImmutable('2026-01-02 03:04:05.123456')], [Column::date(), new DateTimeImmutable('2026-01-02')], [Column::timestampTz(), new DateTimeImmutable('2026-01-02T03:04:05+00:00')],
            [Column::uuid(), '11111111-1111-1111-1111-111111111111'], [Column::json(), '{"a": [1, 2.5]}'], [Column::bytes(), "a\0\xff"],
            [Column::duration(), new DateInterval('PT1M30S')], [Column::months(), new DateInterval('P1Y2M')], [Column::interval(), new DateInterval('P1M1D')],
            [Column::array(Column::integer()), [1, 2, null]], [Column::inet(), '10.0.0.1/8'],
        ] as [$type, $value]) {
            // PHP runs once for each: a procedure of each type
            $given = new DbProcedure('given', in: ['a' => $type], out: ['b' => $type, 'none' => $type], body: static fn ($a, $b) => $b->set($a->b, $a->a));
            $same = new DbProcedure('given', in: ['a' => $type], out: ['a' => $type], body: ['postgres' => 'LANGUAGE plpgsql AS $$ BEGIN END $$', 'mysql' => 'BEGIN END']);
            $kind = $type->type->kind->name;
            $db->execute(new CreateProcedure($given));
            self::assertEquals(['b' => $value, 'none' => null], $db->fetchOne($given($value)), $kind);
            $db->execute(new DropProcedure($given));
            $db->execute(new CreateProcedure($same));
            self::assertEquals(['a' => $value], $db->fetchOne($same($value)), $kind);
            $db->execute(new DropProcedure($same));
        }
    }

    #[TestDox('A procedure replaced by one with a mistake stays as it was')]
    public function testReplacedByMistake(): void
    {
        $db = $this->db();
        $of = static fn (mixed $body): DbProcedure => new DbProcedure('kept', out: ['n' => Column::integer()], body: $body);
        $db->execute(new CreateProcedure($of(static fn ($a, $b) => $b->set($a->n, 1)), orReplace: true));

        try {
            $db->execute(new CreateProcedure($of(['postgres' => 'RETURN (((', 'mysql' => 'BEGIN (((']), orReplace: true));
            self::fail('It has a mistake.');
        } catch (QueryException) {
        }

        self::assertSame(1, $db->fetchValue($of(null)()));
        self::assertSame(['kept'], $db->schema()->procedures());
        self::assertTrue($db->isAtomic(new CreateProcedure($of(static fn ($a, $b) => $b->set($a->n, 2)), orReplace: true)));
    }

    #[TestDox('Refused in PHP: a number of values, a type that does not fit, two types of one name; mistakes of a string')]
    public function testRefused(): void
    {
        $p = new DbProcedure('p', ['n' => Column::integer()], ['m' => Column::integer()]);
        $db = $this->db();

        foreach ([
            'p(n) takes 1 values, 2 given' => static fn () => $p(1, 2),
            '"n" of p() is integer, string given' => static fn () => $p('5'),
            'of one type' => static fn () => new DbProcedure('p', ['n' => Column::integer()], ['n' => Column::text()]),
            'names each of its parameters once' => static fn () => new DbProcedure('p', ['n' => Column::integer()], order: ['m']),
            'has a type only' => static fn () => new DbProcedure('p', ['n' => Column::integer()->primaryKey()]),
            'is described without its body' => static fn () => $db->execute(new CreateProcedure($p)),
            'is not written for' => static fn () => $db->execute(new CreateProcedure(new DbProcedure('p', body: ['oracle' => '…']))),
        ] as $message => $wrong) {
            try {
                $wrong();
                self::fail($message);
            } catch (\LogicException|PlacementException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        foreach ([
            'CALL is of a procedure' => "CALL {$this->accounts()}(1)",
            'p(n) takes 1 values, 0 given' => "CALL {$p}()",
            'A procedure is a statement of its own' => "SELECT {$p}(1) AS a",
            'a trigger returns nothing, nor does a procedure' => 'CREATE PROCEDURE q (IN n integer) BEGIN RETURN 1; END',
            'The parameter "n" is given twice' => 'CREATE PROCEDURE q (IN n integer, OUT n integer) BEGIN END',
            'There is no variable "k"' => 'CREATE PROCEDURE q (IN n integer) BEGIN SET k = 1; END',
            'says its name and types itself' => "CREATE PROCEDURE {$p} () BEGIN END",
        ] as $message => $sql) {
            try {
                Sql::statement($sql); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
                self::fail($message);
            } catch (SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    /** @return Table<array{id: Column<NumericType>, rest: Column<NumericType>}> */
    protected function accounts(): Table
    {
        return new Table('accounts', columns: ['id' => Column::integer(), 'rest' => Column::decimal(10, 2)]);
    }

    protected function db(): Connection
    {
        return new Connection($this->pdo ?? throw new \LogicException('No connection.'));
    }

    private function drop(): void
    {
        $this->db()->execute(new DropFunction('paid', ifExists: true));

        foreach (self::NAMES as $name) {
            $this->db()->execute(new DropProcedure($name, ifExists: true));
        }
    }
}
