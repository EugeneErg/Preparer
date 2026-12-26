<?php

declare(strict_types=1);

namespace Tests\Syntax;

use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Enum\CheckOption;
use EugeneErg\Preparer\Enum\OnCommit;
use EugeneErg\Preparer\Ddl\DropDatabase;
use EugeneErg\Preparer\Ddl\CreateTableLike;
use EugeneErg\Preparer\Ddl\CreateDatabase;
use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Ddl\CreateSchema;
use EugeneErg\Preparer\Ddl\CreateSequence;
use EugeneErg\Preparer\Ddl\DropSequence;
use EugeneErg\Preparer\Ddl\RestartSequence;
use EugeneErg\Preparer\Schema\Sequence;
use EugeneErg\Preparer\Ddl\SetConstraints;
use EugeneErg\Preparer\Range;
use EugeneErg\Preparer\Schema\Partition;
use EugeneErg\Preparer\Access\Privilege;
use EugeneErg\Preparer\Access\Role;
use EugeneErg\Preparer\Ddl\CreatePolicy;
use EugeneErg\Preparer\Ddl\DropPolicy;
use EugeneErg\Preparer\Enum\RowSecurity;
use EugeneErg\Preparer\Ddl\AnalyzeTable;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\CreateTableAs;
use EugeneErg\Preparer\Ddl\CreateView;
use EugeneErg\Preparer\Ddl\DropIndex;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Ddl\RenameTable;
use EugeneErg\Preparer\Ddl\TruncateTable;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\ReferenceAction;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\View;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** DDL in the string syntax: each case written as a string and with objects, the same SQL in both dialects (docs/ddl.md). */
final class DdlSyntaxTest extends TestCase
{
    #[TestDox('CREATE TEMPORARY TABLE, DROP TEMPORARY TABLE; ON COMMIT is of a temporary one')]
    public function testTemporary(): void
    {
        $found = new Table('found', columns: ['id' => Column::integer()]);
        $this->assertSame2(
            static fn (): Statement => new CreateTable($found, temporary: true),
            static fn (): Statement => Sql::statement('CREATE TEMPORARY TABLE found (id integer NOT NULL) ON COMMIT PRESERVE ROWS'),
        );
        $this->assertSame2(
            static fn (): Statement => new DropTable([$found], ifExists: true, temporary: true),
            static fn (): Statement => Sql::statement("DROP TEMPORARY TABLE IF EXISTS {$found}"),
        );
        $postgres = new PostgresCompiler();
        self::assertSame('CREATE TEMPORARY TABLE "found" ("id" integer NOT NULL) ON COMMIT DROP', $postgres->compile(new CreateTable($found, temporary: true, onCommit: OnCommit::Drop))->sql);
        self::assertSame(
            'CREATE TEMPORARY TABLE "found" ON COMMIT DELETE ROWS AS SELECT 1 AS "id"',
            $postgres->compile(Sql::statement('CREATE TEMPORARY TABLE found ON COMMIT DELETE ROWS AS SELECT 1 AS id'))->sql,
        );

        $this->expectException(SyntaxException::class);
        $this->expectExceptionMessage('ON COMMIT is of a temporary table');
        Sql::statement('CREATE TABLE found (id integer NOT NULL) ON COMMIT DROP');
    }

    #[TestDox('CREATE, ALTER, DROP SEQUENCE and NEXT VALUE FOR')]
    public function testSequences(): void
    {
        $numbers = new Sequence('numbers', start: 100, step: -5, schema: 'shop');
        $this->assertSame2(
            static fn (): Statement => new CreateSequence($numbers, ifNotExists: true),
            static fn (): Statement => Sql::statement('CREATE SEQUENCE IF NOT EXISTS shop.numbers INCREMENT BY -5 START WITH 100'),
        );
        $this->assertSame2(
            static fn (): Statement => new RestartSequence($numbers, with: -7),
            static fn (): Statement => Sql::statement("ALTER SEQUENCE {$numbers} RESTART WITH -7"),
        );
        $this->assertSame2(
            static fn (): Statement => new DropSequence($numbers, ifExists: true),
            static fn (): Statement => Sql::statement('DROP SEQUENCE IF EXISTS shop.numbers'),
        );
        $this->assertSame2(
            static fn (): Statement => new SelectQuery(['n' => $numbers->next()]),
            static fn (): Statement => Sql::select('SELECT NEXT VALUE FOR shop.numbers AS n'),
        );

        $this->expectException(SyntaxException::class);
        $this->expectExceptionMessage('Write NEXT VALUE FOR doc_numbers');
        Sql::select("SELECT nextval('numbers') AS n");
    }

    #[TestDox('CREATE INDEX … INCLUDE (…), USING gin (…)')]
    public function testIndexKinds(): void
    {
        $posts = new Table('posts', columns: ['id' => Column::integer(), 'user_id' => Column::integer(), 'tags' => Column::array(Column::varchar(20)), 'marks' => Column::array(Column::text())]);
        $this->assertSame2(
            static fn (): Statement => new CreateIndex('i', $posts, [$posts->user_id], include: ['id']),
            static fn (): Statement => Sql::statement("CREATE INDEX i ON {$posts} (user_id) INCLUDE (id)"),
        );
        $this->assertSame2(
            static fn (): Statement => new CreateIndex('i', $posts, [$posts->tags], gin: true),
            static fn (): Statement => Sql::statement("CREATE INDEX i ON {$posts} USING gin (tags)"),
        );
        $postgres = new PostgresCompiler();
        self::assertSame('CREATE INDEX "i" ON "posts" USING gin ((CAST("tags" AS text[])))', $postgres->compile(new CreateIndex('i', $posts, [$posts->tags], gin: true))->sql);
        self::assertSame('CREATE INDEX "i" ON "posts" USING gin ("marks")', $postgres->compile(new CreateIndex('i', $posts, [$posts->marks], gin: true))->sql);

        $this->expectException(SyntaxException::class);
        $this->expectExceptionMessage('USING gin is not unique');
        Sql::statement("CREATE UNIQUE INDEX i ON {$posts} USING gin (tags)");
    }

    #[TestDox('DEFERRABLE of a column and of the table; SET CONSTRAINTS')]
    public function testDeferrable(): void
    {
        $postgres = new PostgresCompiler();
        $users = new Table('users');
        $orders = new Table('orders', columns: [
            'user_id' => Column::integer()->references($users->getInteger('id'))->deferrable(),
            'place' => Column::integer()->unique()->deferrable(immediate: true),
        ]);
        $orders->unique(['user_id', 'place'], deferrable: true);

        foreach ([
            [new CreateTable($orders), 'CREATE TABLE orders (user_id integer NOT NULL REFERENCES users (id) DEFERRABLE INITIALLY DEFERRED, place integer NOT NULL UNIQUE DEFERRABLE,
                UNIQUE (user_id, place) DEFERRABLE INITIALLY DEFERRED)'],
            [new SetConstraints(deferred: true), 'SET CONSTRAINTS ALL DEFERRED'],
            [new SetConstraints(deferred: false, names: ['a', 'b'], schema: 's'), 'SET CONSTRAINTS s.a, s.b IMMEDIATE'],
        ] as [$object, $string]) {
            self::assertSame($postgres->compile($object)->sql, $postgres->compile(Sql::statement($string))->sql);
        }

        $this->expectException(SyntaxException::class);
        $this->expectExceptionMessage('The column has several keys');
        Sql::statement('CREATE TABLE t (id integer NOT NULL UNIQUE REFERENCES users (id) DEFERRABLE)');
    }

    #[TestDox('UNIQUE (… WITHOUT OVERLAPS) [WHERE (…)]; EXCLUDE is told the one spelling')]
    public function testWithoutOverlaps(): void
    {
        $columns = ['room' => Column::integer(), 'during' => Column::range(Column::integer()), 'off' => Column::boolean()];
        $bookings = new Table('bookings', columns: $columns);
        $bookings->unique(['room'], 'one_at_a_time', withoutOverlaps: 'during', where: $bookings->off->not());
        $this->assertSame2(
            static fn (): Statement => new CreateTable($bookings),
            static fn (): Statement => Sql::statement('CREATE TABLE bookings (room integer NOT NULL, during int4range NOT NULL, off boolean NOT NULL,
                CONSTRAINT one_at_a_time UNIQUE (room, during WITHOUT OVERLAPS) WHERE (NOT off))'),
        );
        $plain = new Table('bookings', columns: $columns);
        self::assertSame(
            'ALTER TABLE "bookings" ADD CONSTRAINT "bookings_room_during_excl" EXCLUDE USING gist ("room" WITH =, "during" WITH &&) DEFERRABLE INITIALLY DEFERRED',
            (new PostgresCompiler())->compile(Sql::statement("ALTER TABLE {$plain} ADD UNIQUE (room, during WITHOUT OVERLAPS) DEFERRABLE INITIALLY DEFERRED"))->sql,
        );

        $this->expectException(SyntaxException::class);
        $this->expectExceptionMessage('Write UNIQUE (room, during WITHOUT OVERLAPS)');
        Sql::statement('ALTER TABLE bookings ADD EXCLUDE USING gist (room WITH =, during WITH &&)');
    }

    #[TestDox('CHECK of a column: made with it, changed with it, dropped')]
    public function testColumnCheck(): void
    {
        $positive = Column::integer()->check(static fn ($v) => $v->greater(0));
        $goods = new Table('goods');
        $this->assertSame2(
            static fn (): Statement => new AlterTable($goods, ['price' => $positive]),
            static fn (): Statement => Sql::statement('ALTER TABLE goods ADD COLUMN price integer NOT NULL CHECK (price > 0)'),
        );
        $postgres = new PostgresCompiler();
        self::assertSame(
            'ALTER TABLE "goods" DROP CONSTRAINT IF EXISTS "goods_price_check";' . "\n" . 'ALTER TABLE "goods" RENAME COLUMN "price" TO "cost";' . "\n"
                . 'ALTER TABLE "goods" ADD CONSTRAINT "goods_cost_check" CHECK ("cost" > 5)',
            $postgres->compile(new AlterTable($goods, ['price' => Column::rename('cost')->check(static fn ($v) => $v->greater(5))]))->sql,
        );
        self::assertSame('ALTER TABLE "goods" DROP CONSTRAINT IF EXISTS "goods_price_check"', $postgres->compile(new AlterTable($goods, ['price' => Column::keep()->withoutCheck()]))->sql);
        self::assertStringContainsString(
            'ADD CONSTRAINT "goods_price_check" CHECK ("price" > 0)',
            $postgres->compile(Sql::statement('ALTER TABLE goods MODIFY COLUMN price bigint NOT NULL CHECK (price > 0)'))->sql,
        );
    }

    #[TestDox('ANALYZE of tables, of columns of one')]
    public function testAnalyze(): void
    {
        [$a, $b] = [new Table('a'), new Table('b', 's')];
        $this->assertSame2(static fn (): Statement => new AnalyzeTable([$a, $b]), static fn (): Statement => Sql::statement('ANALYZE a, s.b'));
        self::assertSame('ANALYZE "a" ("x", "y")', (new PostgresCompiler())->compile(Sql::statement('ANALYZE a (x, y)'))->sql);

        foreach (['ANALYZE TABLE a' => 'ANALYZE …', 'ANALYZE a (x), b' => 'of one table'] as $sql => $message) {
            try {
                Sql::statement($sql);
                self::fail('Read: ' . $sql);
            } catch (SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    #[TestDox('CREATE POLICY, DROP POLICY, … ROW LEVEL SECURITY')]
    public function testPolicies(): void
    {
        $orders = new Table('orders', columns: ['id' => Column::integer(), 'total' => Column::integer()]);
        // PostgreSQL's alone
        $same = static fn (\Closure $object, \Closure $string) => self::assertSame((new PostgresCompiler())->compile($object())->sql, (new PostgresCompiler())->compile($string())->sql);
        $same(
            static fn (): Statement => new CreatePolicy('a', $orders, static fn (Table $o) => $o->getInteger('id')->greater(1), static fn (Table $o) => $o->getInteger('total')->greater(2), Privilege::Update, [new Role('app')], true, true),
            static fn (): Statement => Sql::statement("CREATE OR REPLACE POLICY a ON {$orders} AS RESTRICTIVE FOR UPDATE TO app USING (id > 1) WITH CHECK (total > 2)"),
        );
        $same(static fn (): Statement => new DropPolicy('a', $orders, true), static fn (): Statement => Sql::statement('DROP POLICY IF EXISTS a ON orders'));

        foreach (RowSecurity::cases() as $case) {
            $same(static fn (): Statement => new AlterTable($orders, rowSecurity: $case), static fn (): Statement => Sql::statement("ALTER TABLE orders {$case->value} ROW LEVEL SECURITY")); // @phpstan-ignore preparer.rawInterpolation (words of the statement)
        }

        foreach (['FOR INSERT USING (id > 1)' => 'WITH CHECK', 'FOR DELETE WITH CHECK (id > 1)' => 'using: only', '' => 'without a condition', 'USING (nope > 1)' => 'nope'] as $rest => $message) {
            try {
                Sql::statement("CREATE POLICY a ON {$orders} {$rest}"); // @phpstan-ignore preparer.rawInterpolation (words of the statement)
                self::fail('Read: ' . $rest);
            } catch (SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    #[TestDox('PARTITION BY … (PARTITION … FOR VALUES …); ADD, DROP, DETACH PARTITION')]
    public function testPartitions(): void
    {
        $events = new Table('events', columns: ['at' => Column::date(), 'n' => Column::integer()]);
        $this->assertSame2(
            static fn (): Statement => new CreateTable((clone $events)->partitionByRange('at', ['a' => Range::of(null, '2026-01-01'), 'b' => Range::of('2026-01-01', null)])),
            static fn (): Statement => Sql::statement("CREATE TABLE events (at date NOT NULL, n integer NOT NULL) PARTITION BY RANGE (at) (
                PARTITION a FOR VALUES FROM (MINVALUE) TO ('2026-01-01'), PARTITION b FOR VALUES FROM ('2026-01-01') TO (MAXVALUE))"),
        );
        $this->assertSame2(
            static fn (): Statement => new CreateTable((clone $events)->partitionByHash('n', 4)),
            static fn (): Statement => Sql::statement('CREATE TABLE events (at date NOT NULL, n integer NOT NULL) PARTITION BY HASH (n) PARTITIONS 4'),
        );
        $this->assertSame2(
            static fn (): Statement => new AlterTable($events, partitions: ['c' => [1, -2], 'a' => Partition::drop(), 'b' => Partition::detach()]),
            static fn (): Statement => Sql::statement("ALTER TABLE {$events} ADD PARTITION c FOR VALUES IN (1, -2), DROP PARTITION a, DETACH PARTITION b"),
        );
        self::assertStringEndsWith(
            'CREATE TABLE "events_r" PARTITION OF "events" DEFAULT',
            (new PostgresCompiler())->compile(Sql::statement('CREATE TABLE events (n integer NOT NULL) PARTITION BY LIST (n) (PARTITION r DEFAULT)'))->sql,
        );
    }

    #[TestDox('COMMENT ON TABLE and COLUMN; COMMENT inside a definition is told the one spelling')]
    public function testComments(): void
    {
        $this->assertSame2(
            static fn (): Statement => new AlterTable(new Table('goods', 'shop'), comment: "It's"),
            static fn (): Statement => Sql::statement("COMMENT ON TABLE shop.goods IS 'It''s'"),
        );
        $goods = new Table('goods', columns: ['price' => Column::integer()]);
        $this->assertSame2(
            static fn (): Statement => new AlterTable($goods, ['price' => Column::keep()->comment('x')]),
            static fn (): Statement => Sql::statement("COMMENT ON COLUMN {$goods}.price IS 'x'"),
        );

        $this->expectExceptionMessage("COMMENT ON COLUMN t.price IS '…'");
        Sql::statement("CREATE TABLE goods (price integer NOT NULL COMMENT 'x')");
    }

    #[TestDox('CREATE TABLE: types by their common names, identity, defaults, keys, references, checks')]
    public function testCreateTable(): void
    {
        $this->assertSame2(
            static function (): Statement {
                $users = new Table('users');
                $orders = new Table('orders', 'shop', [
                    'id' => Column::bigInt()->identity()->primaryKey(),
                    'user_id' => Column::bigInt()->notNull()->references($users->getInteger('id'), ReferenceAction::Cascade),
                    'code' => Column::uuid()->nullable(),
                    'total' => Column::decimal(12, 2)->notNull()->default(0)->check(static fn ($v) => $v->greaterOrEquals(0)),
                    'paid' => Column::boolean()->notNull()->default(false),
                    'created_at' => Column::timestampTz()->notNull()->default(Sql::now()),
                    'payload' => Column::json()->nullable(),
                ]);
                $orders->addConstraint(Constraint::unique(['code'], 'orders_code'));

                return new CreateTable($orders, ifNotExists: true);
            },
            static fn (): Statement => Sql::statement("
                CREATE TABLE IF NOT EXISTS shop.orders (
                    id bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                    user_id bigint NOT NULL REFERENCES users (id) ON DELETE CASCADE,
                    code uuid NULL,
                    total numeric(12, 2) NOT NULL DEFAULT 0 CHECK (total >= 0),
                    paid boolean NOT NULL DEFAULT false,
                    created_at timestamp with time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    payload jsonb NULL,
                    CONSTRAINT orders_code UNIQUE (code)
                )
            "),
        );
    }

    #[TestDox('Types of either database by their own names: sizes, UNSIGNED, ENUM values, COLLATE, BIT, YEAR')]
    public function testTypes(): void
    {
        $this->assertSame2(
            static fn (): Statement => new CreateTable(new Table('t', columns: [
                'a' => Column::integer(1, true),
                'b' => Column::enum(['x', "y's"]),
                'c' => Column::string(10)->caseInsensitive()->nullable(),
                'd' => Column::bits(5)->nullable(),
                'e' => Column::dateTime(false, 3)->nullable(),
                'f' => Column::string(bytes: 16777215)->nullable(),
                'g' => Column::year()->nullable(),
                'h' => Column::json(verbatim: true)->nullable(),
                'i' => Column::bytes(16, true)->nullable(),
                'j' => Column::dateTime(false, 0)->nullable(),
                'k' => Column::dateTime(true, 0)->nullable(),
            ])),
            static fn (): Statement => Sql::statement("CREATE TABLE t (a TINYINT UNSIGNED NOT NULL, b ENUM('x', 'y''s') NOT NULL,
                c VARCHAR(10) COLLATE utf8mb4_0900_as_ci NULL, d BIT(5) NULL, e TIMESTAMP(3) NULL, f MEDIUMTEXT NULL, g YEAR NULL,
                h JSON NULL, i BINARY(16) NULL, j TIMESTAMP(0) NULL, k TIMESTAMP(0) WITH TIME ZONE NULL)"),
        );
        self::assertSame(
            'CREATE TABLE "t" ("a" time(3) with time zone NOT NULL)',
            (new PostgresCompiler())->compile(Sql::statement('CREATE TABLE t (a time(3) with time zone NOT NULL)'))->sql,
        );

        foreach ([
            'Unexpected "("' => 'CREATE TABLE t (a timestamp with time zone(0))',
            'Write timestamp(0) with time zone' => 'CREATE TABLE t (a timestamptz(0))',
            'Write time(3)' => 'CREATE TABLE t (a time(3) without time zone)',
        ] as $message => $sql) {
            try {
                Sql::statement($sql);
                self::fail('Parsed: ' . $sql);
            } catch (SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    #[TestDox('CREATE INDEX with descending parts; a partial index (WHERE) is PostgreSQL\'s, E15 in MySQL')]
    public function testIndexOptions(): void
    {
        $this->assertSame2(
            static function (): Statement {
                $t = new Table('t');

                return new CreateIndex('t_recent', $t, [$t->getBoolean('active'), new \EugeneErg\Preparer\Query\Order($t->getDateTime('created')->expression, true)]);
            },
            static fn (): Statement => Sql::statement('CREATE INDEX t_recent ON t (active ASC, created DESC)'),
        );

        $objects = static function (): Statement {
            $t = new Table('t');

            return new CreateIndex('t_live', $t, [$t->getString('email')], where: $t->getBoolean('active')->equals(true));
        };
        self::assertSame(
            'CREATE INDEX "t_n" ON "t" ("n" NULLS FIRST)',
            (new PostgresCompiler())->compile(Sql::statement('CREATE INDEX t_n ON t (n NULLS FIRST)'))->sql,
        );
        $string = Sql::statement('CREATE INDEX t_live ON t (email) WHERE active = true');
        self::assertSame((new PostgresCompiler())->compile($objects())->sql, (new PostgresCompiler())->compile($string)->sql);
        self::assertSame('CREATE INDEX "t_live" ON "t" ("email") WHERE "active" = TRUE', (new PostgresCompiler())->compile($string)->sql);

        $this->expectException(\EugeneErg\Preparer\Exception\PlacementException::class);
        $this->expectExceptionMessage('[E15]');
        (new MySqlCompiler('8.0.46'))->compile($string);
    }

    #[TestDox('CREATE TABLE … AS, a table object with its columns, CREATE INDEX on expressions, views, schemas')]
    public function testOthers(): void
    {
        $users = static fn (): Table => new Table('users', columns: [
            'id' => Column::bigInt()->identity()->primaryKey(),
            'email' => Column::varchar(255)->notNull(),
            'balance' => Column::decimal(12, 2)->notNull()->default(0),
        ]);
        $this->assertSame2(
            static fn (): Statement => new CreateTable($users()),
            static fn (): Statement => Sql::statement("CREATE TABLE {$users()}"),
        );
        $this->assertSame2(
            static function () use ($users): Statement {
                $u = $users();

                return new CreateTableAs(new Table('rich'), new SelectQuery(['email' => $u->email], (new Rows())->from($u)->where($u->balance->greater(100))));
            },
            static fn (): Statement => Sql::statement("CREATE TABLE rich AS SELECT u.email FROM {$users()} u WHERE u.balance > 100"),
        );
        $this->assertSame2(
            static function () use ($users): Statement {
                $u = $users();

                return new CreateIndex('users_email_lower', $u, [$u->email->lower()], unique: true);
            },
            static fn (): Statement => Sql::statement("CREATE UNIQUE INDEX users_email_lower ON {$users()} (lower(email))"),
        );
        $this->assertSame2(
            static fn (): Statement => new DropIndex('users_email_lower', $users()),
            static fn (): Statement => Sql::statement("DROP INDEX users_email_lower ON {$users()}"),
        );
        $this->assertSame2(
            static function () use ($users): Statement {
                $u = $users();

                return new CreateView(new View('big', new SelectQuery(['id' => $u->id], (new Rows())->from($u)->where($u->balance->greater(10)))), orReplace: true);
            },
            static fn (): Statement => Sql::statement("CREATE OR REPLACE VIEW big AS SELECT u.id FROM {$users()} u WHERE u.balance > 10"),
        );
        $this->assertSame2(
            static fn (): Statement => new CreateSchema('app', ifNotExists: true),
            static fn (): Statement => Sql::statement('CREATE SCHEMA IF NOT EXISTS app'),
        );
        $this->assertSame2(
            static fn (): Statement => new DropTable([new Table('a'), new Table('b', 'app')], ifExists: true),
            static fn (): Statement => Sql::statement('DROP TABLE IF EXISTS a, app.b'),
        );
        $this->assertSame2(
            static fn (): Statement => new TruncateTable(new Table('users')),
            static fn (): Statement => Sql::statement('TRUNCATE TABLE users'),
        );
        $this->assertSame2(
            static fn (): Statement => new RenameTable(new Table('users'), 'people'),
            static fn (): Statement => Sql::statement('ALTER TABLE users RENAME TO people'),
        );
    }

    #[TestDox('ALTER TABLE: add, drop, rename, MODIFY (the whole column), ALTER COLUMN (one change, the rest kept)')]
    public function testAlter(): void
    {
        $users = static fn (): Table => new Table('users', columns: [
            'id' => Column::bigInt()->identity()->primaryKey(),
            'email' => Column::varchar(50)->nullable(),
            'balance' => Column::decimal(12, 2)->notNull()->default(0),
        ]);
        $this->assertSame2(
            static function (): Statement {
                $users = new Table('users');

                return (new AlterTable($users, [
                    'phone' => Column::varchar(20)->nullable()->unique(),
                    'fax' => Column::drop(),
                    'name' => Column::rename('full_name'),
                    'balance' => Column::decimal(14, 2)->notNull()->change(),
                ]))
                    ->addConstraint(Constraint::check($users->getNumeric('balance')->less(1000000), 'users_max'))
                    ->dropConstraint('users_email_key');
            },
            static fn (): Statement => Sql::statement('
                ALTER TABLE users ADD COLUMN phone varchar(20) NULL UNIQUE, DROP COLUMN fax, RENAME COLUMN name TO full_name,
                MODIFY COLUMN balance numeric(14, 2) NOT NULL, ADD CONSTRAINT users_max CHECK (balance < 1000000),
                DROP CONSTRAINT users_email_key
            '),
        );
        $this->assertSame2(
            static function () use ($users): Statement {
                $u = $users();

                return new AlterTable($u, [
                    'balance' => Column::keep()->type(ColumnType::decimal(14, 2))->withoutDefault(),
                    'email' => Column::keep()->notNull(),
                ]);
            },
            static fn (): Statement => Sql::statement("
                ALTER TABLE {$users()} ALTER COLUMN balance SET DATA TYPE numeric(14, 2), ALTER balance DROP DEFAULT, ALTER COLUMN email SET NOT NULL
            "),
        );
    }

    #[TestDox('ALTER COLUMN of a table not described: PostgreSQL changes one thing by itself; MySQL so its default only, the rest by Connection, that reads the column')]
    public function testAlterUnknown(): void
    {
        $sql = static fn (string $change): string => 'ALTER TABLE users ALTER COLUMN a ' . $change;
        $pg = new PostgresCompiler();
        $my = new MySqlCompiler('8.0.46');

        foreach ([
            'SET DEFAULT 5' => ['SET DEFAULT 5', 'SET DEFAULT 5'],
            'DROP DEFAULT' => ['DROP DEFAULT', 'DROP DEFAULT'],
            'SET NOT NULL' => ['SET NOT NULL', null],
            'DROP NOT NULL' => ['DROP NOT NULL', null],
            'SET DATA TYPE bigint' => ['TYPE bigint', null],
        ] as $change => [$postgres, $mysql]) {
            $statement = Sql::statement($sql($change)); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
            self::assertSame('ALTER TABLE "users" ALTER COLUMN "a" ' . $postgres, $pg->compile($statement)->sql);

            try {
                self::assertSame('ALTER TABLE `users` ALTER COLUMN `a` ' . $mysql, $my->compile($statement)->sql);
            } catch (PlacementException $e) {
                self::assertNull($mysql);
                self::assertStringContainsString('run the statement by Connection', $e->getMessage());
            }
        }
    }

    #[TestDox('Tables and views from others: AS with names and WITH NO DATA, LIKE, VALUES, CHECK OPTION; several tables emptied; an index built beside the writes; databases')]
    public function testFromOthers(): void
    {
        $users = static fn (): Table => new Table('users', columns: ['id' => Column::integer()->primaryKey(), 'name' => Column::varchar(20)->nullable()]);
        $all = static function (?array $names = null) use ($users): SelectQuery {
            $u = $users();

            return new SelectQuery(array_combine($names ?? ['id', 'name'], [$u->id, $u->name]), (new Rows())->from($u));
        };

        foreach ([
            [new CreateTableAs(new Table('t'), $all(['a', 'b'])), "CREATE TABLE t (a, b) AS SELECT id, name FROM {$users()}", 'CREATE TABLE "t" AS SELECT "t1"."id" AS "a", "t1"."name" AS "b" FROM "users" AS "t1"', null],
            [new CreateTableAs(new Table('t'), $all(), withData: false), "CREATE TABLE t AS SELECT id, name FROM {$users()} WITH NO DATA", 'CREATE TABLE "t" AS SELECT "t1"."id" AS "id", "t1"."name" AS "name" FROM "users" AS "t1" WITH NO DATA', 'CREATE TABLE `t` AS SELECT * FROM (SELECT `t1`.`id` AS `id`, `t1`.`name` AS `name` FROM `users` AS `t1`) AS `q` LIMIT 0'],
            [new CreateTableLike(new Table('t'), new Table('users'), ifNotExists: true), 'CREATE TABLE IF NOT EXISTS t (LIKE users INCLUDING ALL)', 'CREATE TABLE IF NOT EXISTS "t" (LIKE "users" INCLUDING ALL)', 'CREATE TABLE IF NOT EXISTS `t` LIKE `users`'],
            [new CreateView(new View('v', $all(['a', 'b']), checkOption: CheckOption::Cascaded)), "CREATE VIEW v (a, b) AS SELECT id, name FROM {$users()} WITH CHECK OPTION", 'CREATE VIEW "v" AS SELECT "t1"."id" AS "a", "t1"."name" AS "b" FROM "users" AS "t1" WITH CASCADED CHECK OPTION', null],
            [new CreateView(new View('v', $all(), checkOption: CheckOption::Local)), "CREATE VIEW v AS SELECT id, name FROM {$users()} WITH LOCAL CHECK OPTION", 'CREATE VIEW "v" AS SELECT "t1"."id" AS "id", "t1"."name" AS "name" FROM "users" AS "t1" WITH LOCAL CHECK OPTION', null],
            [new TruncateTable([new Table('a'), new Table('b')]), 'TRUNCATE TABLE a, b', 'TRUNCATE TABLE "a", "b" RESTART IDENTITY', 'TRUNCATE TABLE `a`; TRUNCATE TABLE `b`'],
            [new CreateDatabase('app'), 'CREATE DATABASE app', 'CREATE DATABASE "app"', null],
            [new DropDatabase('app', ifExists: true), 'DROP DATABASE IF EXISTS app', 'DROP DATABASE IF EXISTS "app"', null],
        ] as [$object, $sql, $postgres, $mysql]) {
            foreach ([$object, Sql::statement($sql)] as $statement) { // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
                self::assertSame($postgres, implode('; ', (new PostgresCompiler())->compile($statement)->statements()));
                self::assertSame($mysql ?? strtr($postgres, '"', '`'), implode('; ', (new MySqlCompiler('8.0.46'))->compile($statement)->statements()));
            }
        }

        $index = Sql::statement('CREATE UNIQUE INDEX CONCURRENTLY i ON users (id)');
        self::assertSame('CREATE UNIQUE INDEX CONCURRENTLY "i" ON "users" ("id")', (new PostgresCompiler())->compile($index)->sql);
        self::assertSame('CREATE UNIQUE INDEX `i` ON `users` (`id`) LOCK = NONE', (new MySqlCompiler('8.0.46'))->compile($index)->sql);
    }

    #[TestDox('Refusals: NULL or NOT NULL unsaid, FLOAT (other sizes per database), GENERATED ALWAYS, a partial LIKE, columns twice')]
    public function testErrors(): void
    {
        $users = new Table('users', columns: ['id' => Column::bigInt()]);

        foreach ([
            'FLOAT is single precision' => 'CREATE TABLE t (a float NULL)',
            'Write NULL or NOT NULL for "a"' => 'CREATE TABLE t (a integer)',
            'GENERATED ALWAYS forbids' => 'CREATE TABLE t (a integer GENERATED ALWAYS AS IDENTITY)',
            'write (LIKE t INCLUDING ALL)' => 'CREATE TABLE t (LIKE users)',
            '2 column names for 1 columns' => 'CREATE VIEW v (a, b) AS SELECT id FROM users',
            'Write integer' => 'CREATE TABLE t (a int NOT NULL)',
            'Write GENERATED BY DEFAULT AS IDENTITY' => 'CREATE TABLE t (a integer AUTO_INCREMENT PRIMARY KEY)',
            'VARCHAR needs its length' => 'CREATE TABLE t (a varchar NOT NULL)',
            'has its columns already' => "CREATE TABLE {$users} (id integer NOT NULL)",
        ] as $message => $sql) {
            try {
                Sql::statement($sql); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
                self::fail('Parsed: ' . $sql);
            } catch (SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        // a type we do not know is the dialect's own, as written (ColumnType::raw)
        self::assertSame('CREATE TABLE "t" ("a" tsvector NOT NULL)', (new PostgresCompiler())->compile(Sql::statement('CREATE TABLE t (a tsvector NOT NULL)'))->sql);
    }

    /**
     * @param \Closure(): Statement $objects
     * @param \Closure(): Statement $string
     */
    private function assertSame2(\Closure $objects, \Closure $string): void
    {
        foreach ([new PostgresCompiler(), new MySqlCompiler('8.0.46')] as $compiler) {
            self::assertSame($compiler->compile($objects())->sql, $compiler->compile($string())->sql);
        }
    }
}
