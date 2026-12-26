<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Type\StringType;
use EugeneErg\Preparer\Type\NumericType;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Query\SelectQuery;
use Tests\Connection;
use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Enum\Deferrable;
use EugeneErg\Preparer\Enum\OnCommit;
use EugeneErg\Preparer\Ddl\SetConstraints;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\Index;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\ReferenceAction;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** The schema read back from a real database (docs/schema.md): a table created from objects reads as the same table. */
abstract class SchemaResultsTestCase extends TestCase
{
    protected ?Connection $db = null;

    protected ?PDO $pdo = null;

    abstract protected static function connect(): ?PDO;

    abstract protected static function prepare(PDO $pdo): void;

    protected function setUp(): void
    {
        $pdo = static::connect();

        if ($pdo === null) {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        static::prepare($pdo);
        $this->pdo = $pdo;
        $this->db = new Connection($pdo);

        $pdo->exec('DROP VIEW IF EXISTS s_active');

        foreach (['s_lines', 's_orders', 's_users', 's_hand'] as $name) {
            $this->db->execute(new DropTable([new Table($name)], ifExists: true));
        }
    }

    #[TestDox('a temporary table: with an enum, keys, indexes; beside a table of its name; made and dropped in a transaction')]
    public function testTemporary(): void
    {
        $db = $this->db ?? throw new \LogicException('No connection.');
        $columns = ['id' => Column::integer()->primaryKey(), 'mark' => Column::enum(['low', 'high'])->comment('m'), 'name' => Column::varchar(20)->nullable()];
        $all = new Table('s_hand', columns: ['id' => Column::integer()]);
        $db->execute(new CreateTable($all));
        $db->execute((new Rows())->insert($all, ['id' => 7]));

        $mine = new Table('s_hand', columns: $columns, indexes: ['name' => Index::on('name')]);
        $db->begin();
        self::assertTrue($db->isTransactional(new CreateTable($mine, temporary: true)));
        $db->execute(new CreateTable($mine, temporary: true));
        $db->execute((new Rows())->insert($mine, ['id' => 1, 'mark' => 'high', 'name' => 'a']));
        self::assertTrue($db->inTransaction());
        self::assertSame([['id' => 1, 'mark' => 'high']], $db->fetchAll(Sql::select("SELECT m.id, m.mark FROM {$mine} m WHERE m.mark = 'high'")));
        $db->execute(Sql::statement("CREATE TEMPORARY TABLE IF NOT EXISTS s_copy AS SELECT m.id AS id FROM {$mine} m"));
        self::assertSame(1, $db->fetchValue(Sql::select('SELECT c.id FROM s_copy c')));
        $db->execute(new DropTable([$mine, new Table('s_copy')], temporary: true));
        self::assertTrue($db->inTransaction());
        $db->commit();

        // the one all see is as it was
        self::assertSame(7, $db->fetchValue(Sql::select("SELECT h.id FROM {$all} h")));
        $db->execute(Sql::statement('DROP TEMPORARY TABLE IF EXISTS s_hand'));
        self::assertSame([['id' => 7]], $db->fetchAll(Sql::select("SELECT h.id FROM {$all} h")));
        // a type of an enum left nothing behind
        $db->execute(new DropTable([$all]));
        $db->execute(new CreateTable($mine));

        $db->execute(Sql::statement('CREATE TEMPORARY TABLE s_copy (LIKE s_hand INCLUDING ALL)'));
        self::assertSame([], $db->fetchAll(Sql::select('SELECT c.id FROM s_copy c')));
        $db->execute(Sql::statement('DROP TEMPORARY TABLE s_copy'));
    }

    #[TestDox('ON COMMIT of a temporary table: PostgreSQL; MySQL refuses')]
    public function testOnCommit(): void
    {
        $db = $this->db ?? throw new \LogicException('No connection.');
        $t = new Table('s_hand', columns: ['id' => Column::integer(), 'mark' => Column::enum(['low', 'high'])]);

        if ($db->family() === 'mysql') {
            $this->expectException(PlacementException::class);
            $this->expectExceptionMessage('ON COMMIT');
        }

        // again in the next transaction: its type is made anew
        foreach ([1, 2] as $id) {
            $db->transaction(static function () use ($db, $t, $id): void {
                $db->execute(new CreateTable($t, temporary: true, onCommit: OnCommit::Drop));
                $db->execute((new Rows())->insert($t, ['id' => $id, 'mark' => 'low']));
                self::assertSame($id, $db->fetchValue(Sql::select("SELECT t.id FROM {$t} t")));
            });
            self::assertNull($db->schema()->table('s_hand'));
        }

        $db->execute(Sql::statement("CREATE TEMPORARY TABLE {$t} ON COMMIT DELETE ROWS"));
        $db->transaction(static fn () => $db->execute((new Rows())->insert($t, ['id' => 1, 'mark' => 'low'])));
        self::assertSame([], $db->fetchAll(Sql::select("SELECT t.id FROM {$t} t")));
        $db->execute(new DropTable([$t], temporary: true));
    }

    #[TestDox('keys checked at COMMIT: PostgreSQL; read back as they were made; MySQL refuses')]
    public function testDeferrable(): void
    {
        $db = $this->db ?? throw new \LogicException('No connection.');
        $users = new Table('s_users', columns: ['id' => Column::integer()->primaryKey(), 'place' => Column::integer()->unique()->deferrable()]);
        $orders = new Table('s_orders', columns: [
            'id' => Column::integer()->primaryKey(),
            'user_id' => Column::integer()->references($users->id)->deferrable(),
            'other_id' => Column::integer()->nullable()->references($users->id)->deferrable(immediate: true),
        ]);

        if ($db->family() === 'mysql') {
            $this->expectException(PlacementException::class);
            $this->expectExceptionMessage('checked at COMMIT');
        }

        $db->execute(new CreateTable($users));
        $db->execute(new CreateTable($orders));

        // an order of a user not there yet
        $db->transaction(static function () use ($db, $users, $orders): void {
            $db->execute((new Rows())->insert($orders, ['id' => 1, 'user_id' => 5]));
            $db->execute((new Rows())->insert($users, ['id' => 5, 'place' => 1]));
            $db->execute((new Rows())->insert($users, ['id' => 6, 'place' => 2]));
        });
        // places changed by one UPDATE
        $db->execute(Sql::statement("UPDATE {$users} u SET place = 3 - u.place"));
        self::assertSame([['id' => 5, 'place' => 2], ['id' => 6, 'place' => 1]], $db->fetchAll(Sql::select("SELECT u.id, u.place FROM {$users} u ORDER BY u.id")));

        // the other one waits only when told
        $db->transaction(static function () use ($db, $users, $orders): void {
            $db->execute(new SetConstraints(deferred: true, names: ['s_orders_other_id_fkey']));
            $db->execute((new Rows())->insert($orders, ['id' => 2, 'user_id' => 5, 'other_id' => 7]));
            $db->execute((new Rows())->insert($users, ['id' => 7, 'place' => 3]));
            $db->execute(Sql::statement('SET CONSTRAINTS ALL IMMEDIATE'));
        });

        $read = $db->schema()->table('s_orders');
        self::assertNotNull($read);
        $of = [];

        foreach ($read->getConstraints() as $constraint) {
            $of[$constraint->nameIn('s_orders')] = $constraint->deferrable;
        }

        self::assertSame(['s_orders_other_id_fkey' => Deferrable::Immediate, 's_orders_user_id_fkey' => Deferrable::Deferred], $of);
        self::assertSame([['id']], ($db->schema()->table('s_users') ?? $users)->getKeys()); // place may be of two rows for a while
        $db->execute(new DropTable([$orders]));
        $db->execute(new CreateTable($read));

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('s_orders_other_id_fkey');
        $db->execute((new Rows())->insert($read, ['id' => 3, 'user_id' => 5, 'other_id' => 99]));
    }

    #[TestDox('deferrable() is of one key: of none or of several is told at once')]
    public function testDeferrableOfWhat(): void
    {
        $users = new Table('s_users', columns: ['id' => Column::integer()->primaryKey()]);

        foreach ([
            'is of a key' => static fn (): Table => new Table('t', columns: ['a' => Column::integer()->deferrable()]),
            'several keys' => static fn (): Table => new Table('t', columns: ['a' => Column::integer()->unique()->references($users->id)->deferrable()]),
            'CHECK is always' => static fn (): Constraint => Constraint::check($users->id->greater(0))->deferrable(),
        ] as $message => $made) {
            try {
                $made();
                self::fail($message);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    #[TestDox('a rule of a column: one of its own type for any table, changed, kept through a new name and type, taken away')]
    public function testColumnCheck(): void
    {
        $db = $this->db ?? throw new \LogicException('No connection.');
        $email = Column::varchar(255)->check(static fn ($v) => $v->like('%@%'));
        $users = new Table('s_users', columns: ['id' => Column::integer()->primaryKey(), 'email' => $email]);
        $hand = new Table('s_hand', columns: ['id' => Column::integer()->primaryKey(), 'mail' => $email->nullable()->check(static fn ($v) => $v->length()->greater(5))]);
        $db->execute(new CreateTable($users));
        $db->execute(new CreateTable($hand));
        $refused = static function (string $name, Table $table, array $row) use ($db): void {
            try {
                $db->execute((new Rows())->insert($table, $row));
                self::fail($name);
            } catch (QueryException $e) {
                self::assertStringContainsString($name, $e->getMessage());
            }
        };
        $refused('s_users_email_check', $users, ['id' => 1, 'email' => 'x']);
        $refused('s_hand_mail_check', $hand, ['id' => 1, 'mail' => 'x']);
        $refused('s_hand_mail_check', $hand, ['id' => 1, 'mail' => 'x@y']); // both rules
        $db->execute((new Rows())->insert($users, ['id' => 1, 'email' => 'x@y']));
        $db->execute((new Rows())->insert($hand, ['id' => 1, 'mail' => null]));

        // of a table not described: the old rule is found by the database's word
        $bare = new Table('s_hand');
        $db->execute(new AlterTable($bare, ['mail' => Column::keep()->check(static fn ($v) => $v->equals('all'))]));
        $refused('s_hand_mail_check', $hand, ['id' => 2, 'mail' => 'long@enough']);
        $db->execute(new AlterTable($bare, ['mail' => Column::rename('letter')->check(static fn ($v) => $v->notEquals('no'))]));
        $renamed = new Table('s_hand', columns: ['id' => Column::integer(), 'letter' => Column::varchar(255)->nullable()]);
        $refused('s_hand_letter_check', $renamed, ['id' => 2, 'letter' => 'no']);
        $db->execute((new Rows())->from($renamed)->delete($renamed));
        $db->execute(new AlterTable($bare, ['letter' => Column::varchar(10)->check(static fn ($v) => $v->notEquals('nein'))->nullable()->change()]));
        $refused('s_hand_letter_check', $renamed, ['id' => 2, 'letter' => 'nein']);
        $db->execute(new AlterTable($bare, ['letter' => Column::keep()->withoutCheck(), 'more' => Column::integer()->default(1)->check(static fn ($v) => $v->lessOrEquals($bare->getInteger('id')))]));
        $db->execute((new Rows())->insert($renamed, ['id' => 2, 'letter' => 'nein']));
        $refused('s_hand_more_check', $renamed, ['id' => 0, 'letter' => 'a']);
    }

    #[TestDox('using: old values become new ones by an expression; indexes, keys, rules, the place and the comment stay')]
    public function testUsing(): void
    {
        $db = $this->db ?? throw new \LogicException('No connection.');
        $t = new Table('s_hand', columns: [
            'id' => Column::integer()->primaryKey(),
            'age' => Column::varchar(20)->unique()->default('1 y')->comment('Of a person'),
            'mark' => Column::char(1)->check(static fn ($v) => $v->in('l', 'h')),
            'cents' => Column::integer(1),
        ], indexes: ['both' => Index::on('mark', 'age')]);
        $db->execute(new CreateTable($t));
        $db->execute(Sql::statement("INSERT INTO {$t} (id, age, mark, cents) VALUES (1, '10 y', 'l', 5), (2, '7 y', 'h', 120)"));

        $fails = static function (AlterTable $alter) use ($db): void {
            try {
                $db->execute($alter);
                self::fail('Not refused.');
            } catch (QueryException) {
                self::assertSame(['id', 'age', 'mark', 'cents'], array_map(strval(...), array_keys(($db->schema()->table('s_hand') ?? new Table('no'))->getColumns())));
            }
        };
        // a value that does not go, and two that become one: nothing is changed
        $fails(new AlterTable($t, ['age' => Column::integer()->change(using: static fn (StringType $old) => $old->toInteger())]));
        self::assertTrue($db->isAtomic(new AlterTable($t, ['age' => Column::integer()->change(using: static fn (StringType $old) => $old->toInteger())])), 'what has failed is undone');
        $fails(new AlterTable($t, ['age' => Column::integer()->change(using: static fn (StringType $old) => $old->replace(' y', '')->toInteger()->times(0))]));

        $db->execute(new AlterTable($t, [
            'age' => Column::integer()->comment('Of a person')->change(using: static fn (StringType $old) => $old->replace(' y', '')->toInteger()),
            'mark' => Column::enum(['low', 'high'])->change(using: static fn (StringType $old) => Sql::case()->when($old->equals('l'), 'low')->else('high'))->withoutCheck(),
            'cents' => Column::decimal(10, 2)->change(using: static fn (NumericType $old) => $old->divide(100))->rename('price'),
        ]));
        $read = $db->schema()->table('s_hand') ?? new Table('no');
        self::assertSame(['id', 'age', 'mark', 'price'], array_map(strval(...), array_keys($read->getColumns())));
        self::assertSame('Of a person', $read->getColumns()['age']->comment);
        self::assertEqualsCanonicalizing([['id'], ['age']], $read->getKeys());
        self::assertCount(1, $db->schema()->indexes('s_hand'));
        self::assertEquals(
            [['age' => 10, 'mark' => 'low', 'price' => '0.05'], ['age' => 7, 'mark' => 'high', 'price' => '1.20']],
            $db->fetchAll((new Rows())->from($read)->orderBy($read->id)->select(['age' => $read->age, 'mark' => $read->mark, 'price' => $read->price])),
        );

        // of a table not described: the types are known all the same
        $db->execute(new AlterTable(new Table('s_hand'), ['price' => Column::integer()->change(using: static fn (NumericType $old) => $old->times(100)->toInteger())]));
        self::assertSame(5, $db->fetchValue(Sql::select('SELECT h.price FROM s_hand h WHERE h.id = 1')));
        $db->execute(Sql::statement("ALTER TABLE s_hand ALTER COLUMN price SET DATA TYPE bigint, ADD CHECK (price > 0)"));

        // in a string; NOT NULL stays
        $db->execute(Sql::statement("ALTER TABLE s_hand ALTER COLUMN age SET DATA TYPE varchar(10) USING CONCAT(CAST(age AS text), ' years')"));
        self::assertSame('10 years', $db->fetchValue(Sql::select('SELECT h.age FROM s_hand h WHERE h.id = 1')));
        self::assertFalse(($db->schema()->table('s_hand') ?? $read)->getColumns()['age']->nullable);
    }

    #[TestDox('comments of a table and its columns: made, read back, kept by other changes, changed and taken away')]
    public function testComments(): void
    {
        $db = $this->db ?? throw new \LogicException('No connection.');
        $said = "it's \\ \"both\"\n100% ? `x` /* c */ , COMMENT 'no'";
        $t = (new Table('s_hand', columns: [
            'id' => Column::bigInt()->identity()->primaryKey()->comment('The number'),
            'price' => Column::decimal(10, 2)->nullable()->comment($said),
            'mark' => Column::integer(1)->default(3)->comment('With a CHECK'),
            'plain' => Column::integer(),
        ]))->comment($said);
        $db->execute(new CreateTable($t));
        $comments = static function () use ($db): array {
            $read = $db->schema()->table('s_hand') ?? throw new \LogicException('No table.');

            return ['' => $read->getComment(), ...array_map(static fn (Column $c): ?string => $c->comment, $read->getColumns())];
        };
        self::assertSame(['' => $said, 'id' => 'The number', 'price' => $said, 'mark' => 'With a CHECK', 'plain' => null], $comments());

        // made anew of what was read
        $read = $db->schema()->table('s_hand') ?? throw new \LogicException('No table.');
        $db->execute(new DropTable([$t]));
        $db->execute(new CreateTable($read));
        self::assertSame($said, $comments()['price']);

        // of a table not described: the other changes keep it
        $hand = new Table('s_hand');
        $db->execute(new AlterTable($hand, ['price' => Column::keep()->notNull(), 'mark' => Column::keep()->default(5)]));
        self::assertSame([$said, 'With a CHECK'], [$comments()['price'], $comments()['mark']]);

        $db->execute(new AlterTable($hand, [
            'price' => Column::keep()->comment("New, isn't it")->rename('cost'),
            'mark' => Column::keep()->comment(''),
            'added' => Column::text()->nullable()->comment('Added'),
        ], comment: 'Goods'));
        self::assertSame(['' => 'Goods', 'id' => 'The number', 'cost' => "New, isn't it", 'mark' => null, 'plain' => null, 'added' => 'Added'], $comments());
        self::assertFalse($db->schema()->table('s_hand')->getColumns()['cost']->nullable);

        // written as a whole: exactly what is said
        $db->execute(new AlterTable($hand, ['cost' => Column::decimal(12, 2)->change(), 'plain' => Column::integer()->comment('p')->change()]));
        self::assertSame([null, 'p'], [$comments()['cost'], $comments()['plain']]);

        $db->execute(Sql::statement("COMMENT ON TABLE s_hand IS 'It''s'"));
        $db->execute(Sql::statement("COMMENT ON COLUMN s_hand.cost IS 'With VAT'"));
        $db->execute(Sql::statement("COMMENT ON COLUMN {$hand}.id IS NULL"));
        self::assertSame(["It's", 'With VAT', null], [$comments()[''], $comments()['cost'], $comments()['id']]);
        $db->execute(Sql::statement('COMMENT ON TABLE s_hand IS NULL'));
        self::assertNull($comments()['']);
    }

    #[TestDox('a CHECK with quotes, backslashes and line breaks in its values is read back as it was')]
    public function testQuotedValues(): void
    {
        $db = $this->db ?? throw new \LogicException('No connection.');
        $t = new Table('s_hand', columns: ['name' => Column::varchar(20)]);
        $t->check($t->getString('name')->in("o'ne", 'back\\slash', "two\nlines", '"', '%'));
        $db->execute(new CreateTable($t));
        $read = $db->schema()->table('s_hand');
        self::assertNotNull($read);
        $db->execute(new DropTable([$t]));
        $db->execute(new CreateTable($read));

        foreach (["o'ne", 'back\\slash', "two\nlines", '"', '%'] as $value) {
            self::assertSame(1, $db->execute((new Rows())->insert($t, ['name' => $value])), $value);
        }

        $this->expectException(\EugeneErg\Preparer\Exception\QueryException::class);
        $db->execute((new Rows())->insert($t, ['name' => 'backslash']));
    }

    /** @return array{Table, Table, Table} users, orders, order lines: every option and constraint we write */
    private static function tables(): array
    {
        $users = new Table('s_users', columns: [
            'id' => Column::bigInt()->identity()->primaryKey(),
            'email' => Column::string(255)->unique(),
            'name' => Column::string()->nullable(),
            'nick' => Column::string(20)->caseInsensitive()->nullable(),
            'code' => Column::string(5, true)->default("O'k"),
            'status' => Column::string(10)->default('new'),
            'age' => Column::integer(1, true)->default(0),
            'big' => Column::integer(8, true)->nullable(),
            'mid' => Column::integer(3)->nullable(),
            'small' => Column::integer(2)->default(-5),
            'balance' => Column::decimal(12, 2)->default(12.5),
            'rate' => Column::float(4)->nullable(),
            'ratio' => Column::float()->nullable(),
            'active' => Column::boolean()->default(true),
            'created' => Column::dateTime()->default(Sql::now()),
            'moment' => Column::dateTime(true, 3)->nullable(),
            'born' => Column::date()->nullable(),
            'alarm' => Column::of(ColumnType::time(2))->nullable(),
            'data' => Column::json(['name' => Column::text(), 'tags' => Column::array(Column::json(['n' => Column::integer()]))])->nullable(),
            'token' => Column::uuid()->nullable(),
            'file' => Column::bytes(16, true)->nullable(),
            'blob' => Column::bytes(100)->nullable(),
            'note' => Column::string(bytes: 65535)->nullable(),
            'memo' => Column::string(bytes: 1000)->nullable(),
            'year' => Column::year()->nullable(),
            'level' => Column::enum(['low', 'mid', 'high'])->default('low'),
            'picture' => Column::bytes(65535)->nullable(),
            'mask' => Column::bits(10)->nullable(),
            'price' => Column::money()->nullable(),
            'mac' => Column::macaddr()->nullable(),
            'mac8' => Column::macaddr(8)->nullable(),
            'doc' => Column::json(verbatim: true)->nullable(),
        ]);
        $users->check($users->balance->greaterOrEquals(0));
        $users->check($users->status->in('new', 'paid', 'gone'));
        $users->addConstraint(Constraint::check($users->email->lower()->notEquals('root'), 's_users_not_root'));
        $orders = new Table('s_orders', columns: [
            'id' => Column::integer()->identity(),
            'shop' => Column::integer(),
            'user_id' => Column::bigInt()->references($users->id, onDelete: ReferenceAction::Cascade),
            'number' => Column::integer(),
        ]);
        $orders->addConstraint(Constraint::primaryKey(['id', 'shop']));
        $orders->addConstraint(Constraint::unique(['user_id', 'number'], 's_orders_one_number'));
        $lines = new Table('s_lines', columns: [
            'order_id' => Column::integer(),
            'shop' => Column::integer(),
            'qty' => Column::integer(2, true),
        ]);
        $lines->addConstraint(Constraint::foreignKey(['order_id', 'shop'], [$orders->id, $orders->shop], onUpdate: ReferenceAction::Restrict, name: 's_lines_order'));

        return [$users, $orders, $lines];
    }

    #[TestDox('Created from objects, read back: the same CREATE TABLE in this database')]
    public function testRoundTrip(): void
    {
        $db = $this->db();

        foreach (self::tables() as $table) {
            $db->execute(new CreateTable($table));
            $read = $db->schema()->table($table->getName());
            self::assertNotNull($read, $table->getName());
            self::assertSame(self::normal($db->compile(new CreateTable($table))->sql), self::normal($db->compile(new CreateTable($read))->sql), $table->getName());
        }
    }

    #[TestDox('The read table types queries: a column is the type it has in the database')]
    public function testReadTableTypesQueries(): void
    {
        $db = $this->db();
        [$users] = self::tables();
        $db->execute(new CreateTable($users));
        $read = $db->schema()->table('s_users');
        self::assertNotNull($read);

        self::assertSame(SqlType::String, $read->email->expression->sqlType());
        self::assertSame(SqlType::Numeric, $read->balance->expression->sqlType());
        self::assertSame(SqlType::Boolean, $read->active->expression->sqlType());
        self::assertSame(SqlType::DateTime, $read->created->expression->sqlType());
        self::assertTrue($read->getColumns()['nick']->type->caseInsensitive);
        self::assertSame([1, true], [$read->getColumns()['age']->type->bytes, $read->getColumns()['age']->type->unsigned]);
    }

    #[TestDox('Tables of a schema, schemas, and null for a table that is not there')]
    public function testLists(): void
    {
        $db = $this->db();

        foreach (array_slice(self::tables(), 0, 2) as $table) {
            $db->execute(new CreateTable($table));
        }

        $names = $db->schema()->tables();
        self::assertContains('s_users', $names);
        self::assertContains('s_orders', $names);
        self::assertNotContains('s_lines', $names);
        self::assertNull($db->schema()->table('s_lines'));
        self::assertNotEmpty($db->schema()->schemas());
    }

    #[TestDox('Strings compare by their options in both databases: case-sensitive by default')]
    public function testCaseOptionsInQueries(): void
    {
        $db = $this->db();
        [$users] = self::tables();
        $db->execute(new CreateTable($users));
        $db->execute(Sql::insert("INSERT INTO s_users (email, nick) VALUES ('Ann@x', 'Ann')"));

        self::assertSame(0, $db->fetchValue(Sql::select("SELECT count(*) AS n FROM s_users WHERE email = 'ann@x'")));
        self::assertSame(1, $db->fetchValue(Sql::select("SELECT count(*) AS n FROM s_users WHERE nick = 'ANN'")));
    }

    #[TestDox('An enum sorts in its list\'s order and compares as text, in both databases')]
    public function testEnum(): void
    {
        $db = $this->db();
        [$users] = self::tables();
        $db->execute(new CreateTable($users));
        foreach (['a' => 'high', 'b' => 'low', 'c' => 'mid'] as $email => $level) {
            $db->execute(Sql::insert('INSERT INTO s_users (email, level) VALUES (:email, :level)', ['email' => $email, 'level' => $level]));
        }
        $q = new SelectQuery(['level' => $users->level], (new \EugeneErg\Preparer\Source\Rows())->from($users)->orderBy($users->level));

        self::assertSame(['low', 'mid', 'high'], array_column($db->fetchAll($q), 'level'));
        self::assertSame(['high'], array_column($db->fetchAll(Sql::select("SELECT level FROM {$users} WHERE level < 'l'")), 'level'));

        $this->expectException(\EugeneErg\Preparer\Exception\QueryException::class); // not in the list
        $db->execute(Sql::insert("INSERT INTO s_users (email, level) VALUES ('d', 'none')"));
    }

    #[TestDox('Bits, money, a MAC address and JSON kept as written: the same values in and out of both databases')]
    public function testSpecialValues(): void
    {
        $db = $this->db();
        [$users] = self::tables();
        $db->execute(new CreateTable($users));
        $db->execute((new Rows())->insert($users, [
            'email' => 'a', 'mask' => 5, 'price' => '12.5', 'mac' => '08-00-2B-01-02-0A', 'mac8' => '08-00-2B-01-02-03', 'doc' => '{"b":1,  "a":2, "a":3}',
        ]));
        $db->execute((new Rows())->insert($users, ['email' => 'b', 'mac' => '0800.2b01.0203', 'mac8' => '0800.2b01.0203.0405']));
        $q = new SelectQuery([
            'mask' => $users->mask, 'masked' => $users->mask->equals(5), 'price' => $users->price, 'mac' => $users->mac, 'doc' => $users->doc, 'mac8' => $users->mac8,
        ], (new \EugeneErg\Preparer\Source\Rows())->from($users)->orderBy($users->email));
        $rows = $db->fetchAll($q);

        self::assertSame(5, (int) $rows[0]['mask']);
        self::assertTrue((bool) $rows[0]['masked']);
        self::assertSame('12.50', number_format((float) $rows[0]['price'], 2, '.', ''));
        self::assertSame('08:00:2b:01:02:0a', $rows[0]['mac']);
        self::assertSame('{"b":1,  "a":2, "a":3}', $rows[0]['doc']);
        self::assertSame('08:00:2b:01:02:03', $rows[1]['mac']);
        // of 8 bytes: a 6-byte one gets ff:fe in its middle (EUI-64), as PostgreSQL's macaddr8 does
        self::assertSame(['08:00:2b:ff:fe:01:02:03', '08:00:2b:01:02:03:04:05'], [$rows[0]['mac8'], $rows[1]['mac8']]);
        self::assertNull($rows[1]['mask']);

        $this->expectException(\EugeneErg\Preparer\Exception\QueryException::class);
        $db->execute((new Rows())->insert($users, ['email' => 'c', 'mac' => 'nonsense']));
    }

    #[TestDox('A table not described: values come typed by what the database says in its answer, with no query for it')]
    public function testUndescribedTableValues(): void
    {
        $db = $this->db();
        [$users] = self::tables();
        $db->execute(new CreateTable($users));
        $db->execute((new Rows())->insert($users, ['email' => 'a', 'balance' => 7, 'age' => 3]));
        $row = $db->fetchOne(Sql::select('SELECT id, email, balance, active, created, age, ratio FROM s_users'));
        self::assertNotNull($row);

        self::assertIsInt($row['id']);
        self::assertSame('a', $row['email']);
        self::assertSame('7', rtrim(rtrim((string) $row['balance'], '0'), '.'));
        self::assertTrue($row['active']);
        self::assertInstanceOf(\DateTimeImmutable::class, $row['created']);
        self::assertSame(3, $row['age']);
        self::assertNull($row['ratio']);
    }

    #[TestDox('Indexes read back: on columns and expressions, descending parts; what objects do not hold is the database\'s own DDL')]
    public function testIndexes(): void
    {
        $db = $this->db();
        [$users] = self::tables();
        $db->execute(new CreateTable($users));
        $made = [
            new \EugeneErg\Preparer\Ddl\CreateIndex('s_users_email_lower', $users, [$users->getString('email')->lower()], unique: true),
            new \EugeneErg\Preparer\Ddl\CreateIndex('s_users_recent', $users, [$users->active, new \EugeneErg\Preparer\Query\Order($users->created->expression, true)]),
        ];

        foreach ($made as $index) {
            $db->execute($index);
        }

        $this->pdo()->exec($this->otherIndex());
        $read = $db->schema()->indexes('s_users');
        $objects = array_values(array_filter($read, static fn ($i): bool => $i instanceof \EugeneErg\Preparer\Ddl\CreateIndex));
        $raw = array_values(array_filter($read, static fn ($i): bool => $i instanceof \EugeneErg\Preparer\Ddl\RawDdl));

        self::assertSame(
            array_map(fn ($i): string => $db->compile($i)->sql, $made),
            array_map(fn ($i): string => $db->compile($i)->sql, $objects),
        );
        self::assertCount(1, $raw);

        // the raw one is this database's own: it is created again as it was
        $this->pdo()->exec('DROP INDEX s_users_other' . ($this instanceof MySqlSchemaTest ? ' ON s_users' : ''));
        $db->execute($raw[0]);
        self::assertCount(3, $db->schema()->indexes('s_users'));
    }

    #[TestDox('NULLS NOT DISTINCT: the second NULL is a duplicate; read back; MySQL and PostgreSQL before 15 have none')]
    public function testNullsEqual(): void
    {
        $db = $this->db();
        $t = new Table('s_nulls', columns: [
            'a' => Column::integer()->nullable()->unique(nullsEqual: true),
            'b' => Column::integer()->nullable(),
            'c' => Column::integer()->nullable(),
        ], indexes: ['c' => Index::on('c')->unique(nullsEqual: true)->where(static fn (Table $t) => $t->getInteger('b')->greater(0))]);
        $t->unique(['a', 'b'], nullsEqual: true);
        $string = 'CREATE TABLE s_nulls (a integer NULL UNIQUE NULLS NOT DISTINCT, b integer NULL, c integer NULL, UNIQUE NULLS NOT DISTINCT (a, b))';
        $index = 'CREATE UNIQUE INDEX s_nulls_c_idx ON s_nulls (c) NULLS NOT DISTINCT WHERE b > 0';

        foreach ($this instanceof MySqlSchemaTest ? [$db, new MySqlCompiler()] : [new PostgresCompiler(version: '14.0')] as $lacks) {
            foreach ([$string, $index] as $sql) {
                try {
                    $lacks->compile(Sql::statement($sql));
                    self::fail('Compiled: ' . $sql);
                } catch (PlacementException $e) {
                    self::assertSame(PlacementError::FeatureNotSupported, $e->error);
                }
            }
        }

        if ($this instanceof MySqlSchemaTest) {
            return;
        }

        $db->execute(new CreateTable($t));
        $read = $db->schema()->table('s_nulls');
        self::assertNotNull($read);
        $sql = $db->compile(new CreateTable($read))->sql;
        self::assertSame($db->compile(Sql::statement($string))->sql, $sql);
        self::assertSame([$db->compile(Sql::statement($index))->sql], array_map(static fn ($i): string => $db->compile($i)->sql, $db->schema()->indexes('s_nulls')));
        $db->execute((new Rows())->insert($t, ['a' => 1, 'b' => 5]));

        foreach ([['a' => 1, 'b' => 6], ['a' => 2, 'b' => 7]] as $i => $row) {
            try {
                $db->execute((new Rows())->insert($t, $row));
                self::fail("Inserted: $i");
            } catch (\EugeneErg\Preparer\Exception\QueryException) {
                self::assertSame(1, $db->fetchValue(Sql::select('SELECT COUNT(*) AS n FROM s_nulls')));
            }
        }

        $db->execute((new Rows())->insert($t, ['c' => 1]));
        $this->expectException(\EugeneErg\Preparer\Exception\QueryException::class); // the second NULL in a
        $db->execute((new Rows())->insert($t, ['c' => 2]));
    }

    /** An index our objects do not hold, named s_users_other (GIN, FULLTEXT…). */
    abstract protected function otherIndex(): string;

    #[TestDox('A view read back: typed columns, a source for queries, created again the same')]
    public function testView(): void
    {
        $db = $this->db();
        [$users] = self::tables();
        $db->execute(new CreateTable($users));
        $db->execute((new Rows())->insert($users, ['email' => 'A@x', 'active' => true]));
        $db->execute((new Rows())->insert($users, ['email' => 'B@x', 'active' => false]));
        $query = new SelectQuery(['id' => $users->id, 'mail' => $users->getString('email')->lower()], (new \EugeneErg\Preparer\Source\Rows())->from($users)->where($users->getBoolean('active')));
        $db->execute(new \EugeneErg\Preparer\Ddl\CreateView(new \EugeneErg\Preparer\Source\View('s_active', $query)));

        self::assertContains('s_active', $db->schema()->views());
        $view = $db->schema()->view('s_active');
        self::assertNotNull($view);
        self::assertSame(SqlType::String, $view->mail->expression->sqlType());

        $rows = static fn (\EugeneErg\Preparer\Source\View $v): array => $db->fetchAll(
            new SelectQuery(['id' => $v->id, 'mail' => $v->mail], (new \EugeneErg\Preparer\Source\Rows())->from($v)),
        );
        $before = $rows($view);
        self::assertSame([['id' => 1, 'mail' => 'a@x']], $before);

        $db->execute(new \EugeneErg\Preparer\Ddl\DropView($view));
        $db->execute(new \EugeneErg\Preparer\Ddl\CreateView($view));
        self::assertSame($before, $rows($view));
        self::assertNull($db->schema()->view('s_none'));
    }

    /** A table made by hand, in this database's own words. */
    abstract protected function handMade(): string;

    /** @param Table $table the handMade() table read back */
    abstract protected function checkHandMade(Table $table): void;

    #[TestDox('A table made by hand reads into types and constraints')]
    public function testHandMade(): void
    {
        $this->pdo()->exec($this->handMade());
        $table = $this->db()->schema()->table('s_hand');
        self::assertNotNull($table);
        $this->checkHandMade($table);
    }

    /** The constraints in name order: a key written on a column or on the table is the same key. */
    private static function normal(string $sql): string
    {
        $parts = explode(', CONSTRAINT ', $sql);
        $first = array_shift($parts);
        sort($parts);

        return implode(', CONSTRAINT ', [$first, ...$parts]);
    }

    protected function db(): Connection
    {
        self::assertNotNull($this->db);

        return $this->db;
    }

    protected function pdo(): PDO
    {
        self::assertNotNull($this->pdo);

        return $this->pdo;
    }

    protected static function assertKind(TypeKind $kind, Table $table, string $column): void
    {
        self::assertSame($kind, $table->getColumns()[$column]->type->kind, $column);
    }
}
