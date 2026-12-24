<?php

declare(strict_types=1);

namespace Tests\Access;

use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Access\AccessStatement;
use EugeneErg\Preparer\Access\AlterUser;
use EugeneErg\Preparer\Access\ChangeOwner;
use EugeneErg\Preparer\Access\CreateRole;
use EugeneErg\Preparer\Access\CreateUser;
use EugeneErg\Preparer\Access\DropUser;
use EugeneErg\Preparer\Access\Everyone;
use EugeneErg\Preparer\Access\Grant;
use EugeneErg\Preparer\Access\GrantRole;
use EugeneErg\Preparer\Access\Grantees;
use EugeneErg\Preparer\Access\Privilege;
use EugeneErg\Preparer\Access\RenameUser;
use EugeneErg\Preparer\Access\Revoke;
use EugeneErg\Preparer\Access\RevokeRole;
use EugeneErg\Preparer\Access\Role;
use EugeneErg\Preparer\Access\TablesOf;
use EugeneErg\Preparer\Access\User;
use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Secret;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Type\NumericType;
use EugeneErg\Preparer\Type\StringType;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** Users, roles and rights as text in both dialects, printed (secrets as ***): docs/access.md. */
final class AccessTest extends TestCase
{
    private User $bob;

    private Role $app;

    private Role $deploy;

    protected function setUp(): void
    {
        $this->bob = new User('bob');
        $this->app = new Role('app');
        $this->deploy = new Role('deploy');
    }

    /** @return Table<array{id: Column<NumericType>, email: Column<StringType>, name: Column<StringType>}> */
    private static function users(): Table
    {
        return new Table('users', 'shop', ['id' => Column::bigInt()->primaryKey(), 'email' => Column::varchar(50), 'name' => Column::text()]);
    }

    #[TestDox('CREATE USER: a login role in PostgreSQL (IF NOT EXISTS by a DO block), the password printed as ***')]
    public function testCreateUser(): void
    {
        $users = self::users();
        $this->assertBoth(
            'DO $preparer$ BEGIN IF NOT EXISTS (SELECT FROM pg_catalog.pg_roles WHERE rolname = \'bob\') THEN CREATE ROLE "bob" WITH LOGIN PASSWORD \'***\' CONNECTION LIMIT 5; END IF; END $preparer$',
            'CREATE USER IF NOT EXISTS \'bob\'@\'%\' IDENTIFIED BY \'***\' WITH MAX_USER_CONNECTIONS 5',
            new CreateUser($this->bob, Secret::of("p'w"), ifNotExists: true, connectionLimit: 5),
        );
    }

    #[TestDox('CREATE ROLE')]
    public function testCreateRole(): void
    {
        $users = self::users();
        $this->assertBoth(
            'DO $preparer$ BEGIN IF NOT EXISTS (SELECT FROM pg_catalog.pg_roles WHERE rolname = \'app\') THEN CREATE ROLE "app" WITH NOLOGIN; END IF; END $preparer$',
            'CREATE ROLE IF NOT EXISTS \'app\'@\'%\'',
            new CreateRole($this->app, ifNotExists: true),
        );
    }

    #[TestDox('A connection limit is at least 1 or none: 0 means no connections in PostgreSQL and no limit in MySQL')]
    public function testConnectionLimit(): void
    {
        foreach ([0, -1] as $limit) {
            try {
                (new AlterUser($this->bob))->connectionLimit($limit);
                self::fail('Accepted ' . $limit);
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('canLogin(false)', $e->getMessage());
            }
        }

        $this->expectException(InvalidArgumentException::class);
        new CreateUser($this->bob, connectionLimit: 0);
    }

    #[TestDox('ALTER: password, no connection limit, cannot log in (NOLOGIN / ACCOUNT LOCK)')]
    public function testAlter(): void
    {
        $users = self::users();
        $this->assertBoth(
            'ALTER ROLE "bob" WITH PASSWORD \'***\' CONNECTION LIMIT -1 NOLOGIN',
            'ALTER USER \'bob\'@\'%\' IDENTIFIED BY \'***\' WITH MAX_USER_CONNECTIONS 0 ACCOUNT LOCK',
            (new AlterUser($this->bob))->password(Secret::of('new'))->connectionLimit(null)->canLogin(false),
        );
    }

    #[TestDox('DROP users and roles')]
    public function testDrop(): void
    {
        $users = self::users();
        $this->assertBoth(
            'DROP ROLE IF EXISTS "bob", "app"',
            'DROP USER IF EXISTS \'bob\'@\'%\', \'app\'@\'%\'',
            new DropUser([$this->bob, $this->app], ifExists: true),
        );
    }

    #[TestDox('RENAME: in MySQL the host stays')]
    public function testRename(): void
    {
        $users = self::users();
        $this->assertBoth(
            'ALTER ROLE "bob" RENAME TO "robert"',
            'RENAME USER \'bob\'@\'%\' TO \'robert\'@\'%\'',
            new RenameUser($this->bob, 'robert'),
        );
    }

    #[TestDox('GRANT on a table')]
    public function testGrant(): void
    {
        $users = self::users();
        $this->assertBoth(
            'GRANT SELECT, INSERT ON TABLE "shop"."users" TO "app"',
            'GRANT SELECT, INSERT ON TABLE `shop`.`users` TO \'app\'@\'%\'',
            new Grant([Privilege::Select, Privilege::Insert], $users, [$this->app]),
        );
    }

    #[TestDox('GRANT on columns of one table')]
    public function testGrantColumns(): void
    {
        $users = self::users();
        $this->assertBoth(
            'GRANT SELECT ("email", "name"), UPDATE ("email", "name") ON TABLE "shop"."users" TO "app"',
            'GRANT SELECT (`email`, `name`), UPDATE (`email`, `name`) ON TABLE `shop`.`users` TO \'app\'@\'%\'',
            new Grant([Privilege::Select, Privilege::Update], [$users->email, $users->name], [$this->app]),
        );
    }

    #[TestDox('GRANT on every table of a schema, now and later')]
    public function testGrantAlways(): void
    {
        $users = self::users();
        $this->assertBoth(
            'GRANT SELECT ON ALL TABLES IN SCHEMA "shop" TO "app";
ALTER DEFAULT PRIVILEGES FOR ROLE "deploy" IN SCHEMA "shop" GRANT SELECT ON TABLES TO "app"',
            'GRANT SELECT ON `shop`.* TO \'app\'@\'%\'',
            new Grant([Privilege::Select], TablesOf::always('shop', $this->deploy), [$this->app]),
        );
    }

    #[TestDox('REVOKE, no error when not granted')]
    public function testRevoke(): void
    {
        $users = self::users();
        $this->assertBoth(
            'REVOKE INSERT ON TABLE "shop"."users" FROM "app"',
            'REVOKE IF EXISTS INSERT ON TABLE `shop`.`users` FROM \'app\'@\'%\'',
            new Revoke([Privilege::Insert], $users, [$this->app], ifGranted: true),
        );
    }

    #[TestDox('GRANT and REVOKE take their grantees as a list or as Grantees, and refuse no one when made')]
    public function testGrantees(): void
    {
        $users = self::users();
        $grantees = Grantees::of($this->app, $this->bob);

        self::assertSame($grantees, (new Grant([Privilege::Select], $users, $grantees))->to);
        self::assertSame([$this->app], (new Revoke([Privilege::Select], $users, [$this->app]))->from->toArray());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No one to give to or take from.');

        /** @phpstan-ignore argument.type (the check at runtime is what is tested) */
        new Grant([Privilege::Select], $users, []);
    }

    #[TestDox('GRANT a role: in MySQL it joins the default roles, read and set in the database')]
    public function testGrantRole(): void
    {
        $users = self::users();
        $this->assertBoth(
            'GRANT "app" TO "bob"',
            'GRANT \'app\'@\'%\' TO \'bob\'@\'%\';
SET @preparer_roles = (SELECT GROUP_CONCAT(r SEPARATOR \', \') FROM (SELECT CONCAT(QUOTE(DEFAULT_ROLE_USER), \'@\', QUOTE(DEFAULT_ROLE_HOST)) AS r FROM mysql.default_roles WHERE USER = \'bob\' AND HOST = \'%\' UNION SELECT \'\'\'app\'\'@\'\'%\'\'\') AS preparer_roles);
SET @preparer_sql = CONCAT(\'SET DEFAULT ROLE \', @preparer_roles, \' TO \', \'\'\'bob\'\'@\'\'%\'\'\');
PREPARE preparer_default_roles FROM @preparer_sql;
EXECUTE preparer_default_roles;
DEALLOCATE PREPARE preparer_default_roles;
SET @preparer_roles = NULL, @preparer_sql = NULL',
            new GrantRole([$this->app], [$this->bob]),
        );
    }

    #[TestDox('GRANT a role to be switched on by its member')]
    public function testGrantRoleOff(): void
    {
        $users = self::users();
        $this->assertBoth(
            'GRANT "app" TO "bob" WITH ADMIN TRUE, INHERIT FALSE',
            'GRANT \'app\'@\'%\' TO \'bob\'@\'%\' WITH ADMIN OPTION',
            new GrantRole([$this->app], [$this->bob], withAdminOption: true, inherit: false),
        );
    }

    #[TestDox('REVOKE a role')]
    public function testRevokeRole(): void
    {
        $users = self::users();
        $this->assertBoth(
            'REVOKE "app" FROM "bob"',
            'REVOKE \'app\'@\'%\' FROM \'bob\'@\'%\'',
            new RevokeRole([$this->app], [$this->bob]),
        );
    }

    #[TestDox('Secrets: bound or written in as they are, printed as *** — also in an ordinary query')]
    public function testSecrets(): void
    {
        $compiled = (new MySqlCompiler('8.0.46'))->compile(new CreateUser($this->bob, Secret::of('hunter2')));
        self::assertSame("CREATE USER 'bob'@'%' IDENTIFIED BY 'hunter2'", $compiled->sql);
        self::assertSame("CREATE USER 'bob'@'%' IDENTIFIED BY '***'", $compiled->printable());

        $tokens = new Table('tokens');
        $query = new SelectQuery(['id' => $tokens->getInteger('id')], (new Rows())->from($tokens)->where($tokens->getString('value')->equals(Sql::secret('t0k3n')))
            ->where($tokens->getString('kind')->equals("it's")));
        $compiled = (new PostgresCompiler())->compile($query);
        self::assertSame(['t0k3n', "it's"], $compiled->params);
        self::assertSame(
            'SELECT "t1"."id" AS "id" FROM "tokens" AS "t1" WHERE "t1"."value" = \'***\' AND "t1"."kind" = \'it\'\'s\'',
            $compiled->printable(),
        );
        self::assertSame('***', (string) Secret::of('x'));
        self::assertStringNotContainsString('hunter2', print_r(Secret::of('hunter2'), true));
    }

    #[TestDox('Refusals: what one database cannot mean (E15), and shapes that make no sense')]
    public function testRefusals(): void
    {
        $users = self::users();
        $mysql = new MySqlCompiler('8.0.46');
        $postgres = new PostgresCompiler();

        foreach ([
            new Grant([Privilege::Truncate], $users, [$this->app]),
            new Grant([Privilege::Select], $users, [$this->app], withGrantOption: true),
            new Grant([Privilege::Select], TablesOf::existing('shop'), [$this->app]),
            new Grant([Privilege::Select], $users, [new Everyone()]),
            new Revoke([Privilege::Select], $users, [$this->app], grantOptionOnly: true),
            new Revoke([Privilege::Select], $users, [$this->app], cascade: true),
            new RevokeRole([$this->app], [$this->bob], adminOptionOnly: true),
            new ChangeOwner($users, $this->deploy),
            new CreateUser($this->bob, validUntil: new \DateTimeImmutable('2030-01-01')),
            new CreateUser($this->bob, superuser: true),
        ] as $statement) {
            self::assertRefused($mysql, $statement);
        }

        self::assertRefused(new MySqlCompiler('8.0.29'), new Revoke([Privilege::Select], $users, [$this->app], ifGranted: true));
        self::assertRefused($postgres, new CreateUser(new User('bob', 'localhost')));
        self::assertRefused($postgres, new Grant([Privilege::Select], TablesOf::always('shop'), [$this->app]));
        self::assertRefused(new PostgresCompiler(version: '15.4'), new GrantRole([$this->app], [$this->bob], inherit: false));
        self::assertSame('CREATE ROLE "bob" WITH LOGIN', $postgres->compile(new CreateUser(new User('bob', '%')))->sql);

        $this->expectException(InvalidArgumentException::class);
        $postgres->compile(new Grant([Privilege::Delete], [$users->email], [$this->app]));
    }

    private function assertBoth(string $postgres, string $mysql, AccessStatement $statement): void
    {
        self::assertSame($postgres, (new PostgresCompiler())->compile($statement)->printable());
        self::assertSame($mysql, (new MySqlCompiler('8.0.46'))->compile($statement)->printable());
    }

    private static function assertRefused(PostgresCompiler|MySqlCompiler $compiler, AccessStatement $statement): void
    {
        try {
            $compiler->compile($statement);
        } catch (PlacementException $e) {
            self::assertSame(PlacementError::FeatureNotSupported, $e->error, $e->getMessage());

            return;
        }

        self::fail('Expected E15, the statement compiled: ' . $statement::class);
    }
}
