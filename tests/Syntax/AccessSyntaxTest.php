<?php

declare(strict_types=1);

namespace Tests\Syntax;

use EugeneErg\Preparer\Access\AlterUser;
use EugeneErg\Preparer\Access\ChangeOwner;
use EugeneErg\Preparer\Access\CreateRole;
use EugeneErg\Preparer\Access\CreateUser;
use EugeneErg\Preparer\Access\DropUser;
use EugeneErg\Preparer\Access\Grant;
use EugeneErg\Preparer\Access\GrantRole;
use EugeneErg\Preparer\Access\Privilege;
use EugeneErg\Preparer\Access\RenameUser;
use EugeneErg\Preparer\Access\Revoke;
use EugeneErg\Preparer\Access\RevokeRole;
use EugeneErg\Preparer\Access\Role;
use EugeneErg\Preparer\Access\TablesOf;
use EugeneErg\Preparer\Access\User;
use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Secret;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** Users, roles and rights in the string syntax: as a string and with objects, the same statements in both dialects (docs/access.md). */
final class AccessSyntaxTest extends TestCase
{
    #[TestDox('Users and roles: create, change, rename, drop; the password a Secret, written or bound')]
    public function testUsers(): void
    {
        $bob = new User('bob');
        $this->assertSame2(
            new CreateUser($bob, Secret::of('s3'), ifNotExists: true, connectionLimit: 5),
            Sql::statement('CREATE USER IF NOT EXISTS bob WITH PASSWORD :pw CONNECTION LIMIT 5', ['pw' => Secret::of('s3')]),
        );
        $this->assertSame2(
            new CreateUser(new User('bob', 'localhost'), Secret::of('pw')),
            Sql::statement("CREATE USER 'bob'@'localhost' PASSWORD 'pw'"),
            postgres: false,
        );
        $this->assertSame2(new CreateRole(new Role('app')), Sql::statement('CREATE ROLE app'));
        $this->assertSame2(
            (new AlterUser($bob))->password(Secret::of('x'))->canLogin(false)->connectionLimit(null),
            Sql::statement("ALTER USER bob WITH PASSWORD 'x' NOLOGIN CONNECTION LIMIT NULL"),
        );
        $this->assertSame2((new AlterUser($bob))->canLogin(false), Sql::statement('ALTER USER bob NOLOGIN'));
        $this->assertSame2(new DropUser([$bob, new Role('app')], ifExists: true), Sql::statement('DROP USER IF EXISTS bob, app'));
        $this->assertSame2(new RenameUser($bob, 'robert'), Sql::statement('ALTER USER bob RENAME TO robert'));
        self::assertSame("CREATE USER 'bob'@'%' IDENTIFIED BY '***'", (new MySqlCompiler('8.0.46'))->compile(Sql::statement("CREATE USER bob PASSWORD 'hunter2'"))->printable());
    }

    #[TestDox('Rights: tables, columns, ALL, schemas now (ALL TABLES IN SCHEMA) and always (s.* FOR ROLE), revoke')]
    public function testRights(): void
    {
        $app = new Role('app');
        $users = static fn (): Table => new Table('users', 'shop', ['id' => Column::bigInt(), 'email' => Column::varchar(50), 'name' => Column::text()]);
        $u = $users();
        $this->assertSame2(new Grant([Privilege::Select, Privilege::Insert], $u, [$app, new Role('bob')]), Sql::statement('GRANT SELECT, INSERT ON TABLE shop.users TO app, bob'));
        $this->assertSame2(new Grant([Privilege::Update], [$u->email, $u->name], [$app]), Sql::statement("GRANT UPDATE (email, name) ON {$users()} TO app"));
        $this->assertSame2(new Grant(Privilege::all(), $u, [$app]), Sql::statement('GRANT ALL PRIVILEGES ON shop.users TO app'));
        $this->assertSame2(new Grant([Privilege::Select], TablesOf::existing('shop'), [$app]), Sql::statement('GRANT SELECT ON ALL TABLES IN SCHEMA shop TO app'), mysql: false);
        $this->assertSame2(
            new Grant([Privilege::Select], TablesOf::always('shop', new Role('deploy')), [$app]),
            Sql::statement('GRANT SELECT ON shop.* FOR ROLE deploy TO app'),
        );
        $this->assertSame2(new Revoke([Privilege::Insert], $u, [$app], ifGranted: true), Sql::statement('REVOKE IF EXISTS INSERT ON shop.users FROM app'));
        $this->assertSame2(
            new Revoke([Privilege::Select], $u, [$app], grantOptionOnly: true, cascade: true),
            Sql::statement('REVOKE GRANT OPTION FOR SELECT ON shop.users FROM app CASCADE'),
            mysql: false,
        );
    }

    #[TestDox('Roles of users: GRANT role TO … WITH ADMIN OPTION / INHERIT FALSE, REVOKE; owners')]
    public function testRolesAndOwners(): void
    {
        $app = new Role('app');
        $bob = new Role('bob');
        $this->assertSame2(new GrantRole([$app], [$bob]), Sql::statement('GRANT app TO bob'));
        $this->assertSame2(new GrantRole([$app], [$bob], withAdminOption: true, inherit: false), Sql::statement('GRANT app TO bob WITH ADMIN OPTION, INHERIT FALSE'));
        $this->assertSame2(new RevokeRole([$app], [$bob]), Sql::statement('REVOKE app FROM bob'));
        $this->assertSame2(new ChangeOwner(new Table('users'), new Role('deploy')), Sql::statement('ALTER TABLE users OWNER TO deploy'), mysql: false);
        $this->assertSame2(new ChangeOwner('shop', new Role('deploy')), Sql::statement('ALTER SCHEMA shop OWNER TO deploy'), mysql: false);
    }

    #[TestDox('Refusals: different column lists in one GRANT, GRANT OPTION on a role, a new name with another host')]
    public function testErrors(): void
    {
        foreach ([
            'same columns for every right' => 'GRANT SELECT (a), UPDATE (b) ON t TO app',
            'WITH ADMIN OPTION, rights WITH GRANT OPTION' => 'GRANT app TO bob WITH GRANT OPTION',
            'keeps the host' => "ALTER USER 'bob'@'a' RENAME TO 'bob'@'b'",
            'No value for :pw' => 'CREATE USER bob PASSWORD :pw',
            "Write PASSWORD '…'" => "CREATE USER bob IDENTIFIED BY 'x'",
            'Write NOLOGIN' => 'ALTER USER bob ACCOUNT LOCK',
            'Write CONNECTION LIMIT n' => 'ALTER USER bob MAX_USER_CONNECTIONS 5',
            'NOLOGIN for no connections' => 'ALTER USER bob CONNECTION LIMIT 0',
            'at least 1, or NULL for none' => 'ALTER USER bob CONNECTION LIMIT -5',
            'Write CONNECTION LIMIT NULL' => 'ALTER USER bob CONNECTION LIMIT -1',
            'Write no CONNECTION LIMIT' => 'CREATE USER bob CONNECTION LIMIT NULL',
            'Write ALTER USER name RENAME TO new_name' => 'RENAME USER bob TO robert',
        ] as $message => $sql) {
            try {
                Sql::statement($sql);
                self::fail('Parsed: ' . $sql);
            } catch (SyntaxException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    private function assertSame2(Statement $objects, Statement $string, bool $postgres = true, bool $mysql = true): void
    {
        foreach (array_filter(['pg' => $postgres ? new PostgresCompiler() : null, 'my' => $mysql ? new MySqlCompiler('8.0.46') : null]) as $compiler) {
            try {
                $expected = $compiler->compile($objects)->printable();
            } catch (PlacementException $e) {
                $this->expectExceptionObject($e);
                $compiler->compile($string);

                return;
            }

            self::assertSame($expected, $compiler->compile($string)->printable());
        }
    }
}
