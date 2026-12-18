<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Access\ChangeOwner;
use EugeneErg\Preparer\Access\Role;
use PDO;

/** Skipped unless PREPARER_MYSQL_DSN is set; needs a user that may create users and roles. */
final class MySqlAccessTest extends AccessResultsTestCase
{
    private const ACCOUNTS = "'preparer_bob'@'%', 'preparer_app'@'%', 'preparer_deploy'@'%'";

    protected static function connect(): ?PDO
    {
        $dsn = getenv('PREPARER_MYSQL_DSN');

        return $dsn === false || $dsn === '' ? null : new PDO($dsn);
    }

    protected static function dropObjects(PDO $pdo): void
    {
        $pdo->exec('DROP DATABASE IF EXISTS ' . self::SCHEMA);
    }

    protected static function clean(PDO $pdo): void
    {
        self::dropObjects($pdo);
        $pdo->exec('DROP USER IF EXISTS ' . self::ACCOUNTS);
        $pdo->exec('CREATE DATABASE ' . self::SCHEMA);
    }

    protected function canSelect(PDO $pdo, string $who, string $table, string $privilege): bool
    {
        [$schema, $name] = explode('.', $table);
        $statement = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLE_PRIVILEGES WHERE GRANTEE = ? AND TABLE_SCHEMA = ? AND TABLE_NAME = ? AND PRIVILEGE_TYPE = ?
             UNION ALL SELECT COUNT(*) FROM information_schema.SCHEMA_PRIVILEGES WHERE GRANTEE = ? AND TABLE_SCHEMA = ? AND PRIVILEGE_TYPE = ?',
        );
        $statement->execute(["'$who'@'%'", $schema, $name, $privilege, "'$who'@'%'", $schema, $privilege]);

        return array_sum(array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN))) > 0;
    }

    protected function canOnColumn(PDO $pdo, string $who, string $table, string $column, string $privilege): bool
    {
        [$schema, $name] = explode('.', $table);
        $statement = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMN_PRIVILEGES WHERE GRANTEE = ? AND TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ? AND PRIVILEGE_TYPE = ?',
        );
        $statement->execute(["'$who'@'%'", $schema, $name, $column, $privilege]);

        return (int) $statement->fetchColumn() > 0;
    }

    /** Granted and among the default roles: active at login. */
    protected function roleWorksAtOnce(PDO $pdo, string $member, string $role): bool
    {
        $granted = self::value($pdo, "SELECT COUNT(*) FROM mysql.role_edges WHERE FROM_USER = '$role' AND TO_USER = '$member'");
        $default = self::value($pdo, "SELECT COUNT(*) FROM mysql.default_roles WHERE USER = '$member' AND DEFAULT_ROLE_USER = '$role'");

        return (int) $granted > 0 && (int) $default > 0;
    }

    protected function canLogin(PDO $pdo, string $who): bool
    {
        return self::value($pdo, "SELECT account_locked FROM mysql.user WHERE User = '$who' AND Host = '%'") === 'N';
    }

    protected function createAs(PDO $pdo, string $creator, string $table): void
    {
        $pdo->exec('CREATE TABLE ' . self::SCHEMA . ".$table (id integer)"); // MySQL has no owners: who creates does not matter
    }

    public function ownerOf(string $schema, Role $owner): ?ChangeOwner
    {
        return null;
    }
}
