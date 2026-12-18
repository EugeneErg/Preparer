<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Access\AlterUser;
use EugeneErg\Preparer\Access\ChangeOwner;
use EugeneErg\Preparer\Access\CreateRole;
use EugeneErg\Preparer\Access\CreateUser;
use EugeneErg\Preparer\Access\DropUser;
use EugeneErg\Preparer\Access\Grant;
use EugeneErg\Preparer\Access\GrantRole;
use EugeneErg\Preparer\Access\Privilege;
use EugeneErg\Preparer\Access\Revoke;
use EugeneErg\Preparer\Access\RevokeRole;
use EugeneErg\Preparer\Access\Role;
use EugeneErg\Preparer\Access\TablesOf;
use EugeneErg\Preparer\Access\User;
use EugeneErg\Preparer\Database\Connection;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Secret;
use EugeneErg\Preparer\Source\Table;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Users, roles and rights on a real database, every statement built by the library; what they did is
 * read back from the database's own catalog (docs/access.md).
 */
abstract class AccessResultsTestCase extends TestCase
{
    protected const SCHEMA = 'preparer_access';

    private ?Connection $db = null;

    private ?PDO $pdo = null;

    abstract protected static function connect(): ?PDO;

    /** Drops the schema and whatever the roles own or were given, not the roles. */
    abstract protected static function dropObjects(PDO $pdo): void;

    /** Drops what an earlier run left: the objects and the roles; then creates the schema. */
    abstract protected static function clean(PDO $pdo): void;

    abstract protected function canSelect(PDO $pdo, string $who, string $table, string $privilege): bool;

    abstract protected function canOnColumn(PDO $pdo, string $who, string $table, string $column, string $privilege): bool;

    /** The member gets the role's rights at login without switching it on. */
    abstract protected function roleWorksAtOnce(PDO $pdo, string $member, string $role): bool;

    abstract protected function canLogin(PDO $pdo, string $who): bool;

    /** Creates a table as $creator would (PostgreSQL: SET ROLE), for rights on future tables. */
    abstract protected function createAs(PDO $pdo, string $creator, string $table): void;

    protected function setUp(): void
    {
        $pdo = static::connect();

        if ($pdo === null) {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        static::clean($pdo);
        $this->pdo = $pdo;
        $this->db = new Connection($pdo);
    }

    #[TestDox('Create users and roles, grant on tables, columns and a whole schema, grant roles, take back, lock, drop')]
    public function testLifecycle(): void
    {
        $db = $this->db ?? throw new \LogicException('No connection.');
        $pdo = $this->pdo ?? throw new \LogicException('No PDO.');
        $bob = new User('preparer_bob');
        $app = new Role('preparer_app');
        $deploy = new Role('preparer_deploy');

        $create = new CreateUser($bob, Secret::of("s3cr3t'pw"), ifNotExists: true, connectionLimit: 3);
        self::assertStringNotContainsString('s3cr3t', $db->compile($create)->printable());
        $db->execute($create);
        $db->execute($create); // IF NOT EXISTS, in PostgreSQL by a DO block
        $db->execute(new CreateRole($app));
        $db->execute(new CreateRole($deploy));

        $users = new Table('users', self::SCHEMA, [
            'id' => Column::integer()->primaryKey(),
            'email' => Column::varchar(50)->nullable(),
            'name' => Column::varchar(50)->nullable(),
        ]);
        $db->execute(new CreateTable($users));
        $table = self::SCHEMA . '.users';

        $db->execute(new Grant([Privilege::Select, Privilege::Insert], $users, [$app]));
        $db->execute(new Grant([Privilege::Update], [$users->email], [$app]));
        self::assertTrue($this->canSelect($pdo, 'preparer_app', $table, 'SELECT'));
        self::assertTrue($this->canSelect($pdo, 'preparer_app', $table, 'INSERT'));
        self::assertFalse($this->canSelect($pdo, 'preparer_app', $table, 'DELETE'));
        self::assertTrue($this->canOnColumn($pdo, 'preparer_app', $table, 'email', 'UPDATE'));
        self::assertFalse($this->canOnColumn($pdo, 'preparer_app', $table, 'name', 'UPDATE'));

        // The role works at once, as in PostgreSQL: in MySQL it joins bob's default roles.
        $db->execute(new GrantRole([$deploy], [$bob], inherit: false));
        $db->execute(new GrantRole([$app], [$bob]));
        self::assertTrue($this->roleWorksAtOnce($pdo, 'preparer_bob', 'preparer_app'));
        self::assertFalse($this->roleWorksAtOnce($pdo, 'preparer_bob', 'preparer_deploy'), 'a role granted off was switched on');

        // Every table of the schema, those to come too.
        $owner = $this->ownerOf(self::SCHEMA, $deploy);

        if ($owner !== null) {
            $db->execute($owner); // PostgreSQL: deploy may create tables in the schema
        }

        $db->execute(new Grant([Privilege::Select], TablesOf::always(self::SCHEMA, $deploy), [$app]));
        $this->createAs($pdo, 'preparer_deploy', 'later');
        self::assertTrue($this->canSelect($pdo, 'preparer_app', self::SCHEMA . '.later', 'SELECT'));

        $db->execute(new Revoke([Privilege::Insert], $users, [$app], ifGranted: true));
        $db->execute(new Revoke([Privilege::Insert], $users, [$app], ifGranted: true)); // not granted any more: no error
        self::assertFalse($this->canSelect($pdo, 'preparer_app', $table, 'INSERT'));

        $db->execute(new RevokeRole([$app], [$bob]));
        self::assertFalse($this->roleWorksAtOnce($pdo, 'preparer_bob', 'preparer_app'));

        self::assertTrue($this->canLogin($pdo, 'preparer_bob'));
        $db->execute((new AlterUser($bob))->canLogin(false)->password(Secret::of('other'))->connectionLimit(null));
        self::assertFalse($this->canLogin($pdo, 'preparer_bob'));

        static::dropObjects($pdo);
        $db->execute(new DropUser([$bob, $app, $deploy]));
        self::assertFalse($this->canLogin($pdo, 'preparer_bob'));
    }

    protected static function value(PDO $pdo, string $sql): mixed
    {
        $statement = $pdo->query($sql);

        return $statement === false ? null : $statement->fetchColumn();
    }

    /** ChangeOwner where the dialect has owners; nothing where it has none. */
    abstract public function ownerOf(string $schema, Role $owner): ?ChangeOwner;
}
