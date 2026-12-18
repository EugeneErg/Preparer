<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Access\ChangeOwner;
use EugeneErg\Preparer\Access\Role;
use PDO;

/** Skipped unless PREPARER_PG_DSN is set; needs a user that may create roles. */
final class PostgresAccessTest extends AccessResultsTestCase
{
    private const ROLES = ['preparer_bob', 'preparer_app', 'preparer_deploy'];

    protected static function connect(): ?PDO
    {
        $dsn = getenv('PREPARER_PG_DSN');

        return $dsn === false || $dsn === '' ? null : new PDO($dsn);
    }

    protected static function dropObjects(PDO $pdo): void
    {
        $pdo->exec('DROP SCHEMA IF EXISTS ' . self::SCHEMA . ' CASCADE');

        foreach (self::ROLES as $role) {
            if (self::value($pdo, "SELECT 1 FROM pg_roles WHERE rolname = '$role'")) {
                $pdo->exec("DROP OWNED BY $role");
            }
        }
    }

    protected static function clean(PDO $pdo): void
    {
        self::dropObjects($pdo);
        $pdo->exec('DROP ROLE IF EXISTS ' . implode(', ', self::ROLES));
        $pdo->exec('CREATE SCHEMA ' . self::SCHEMA);
    }

    protected function canSelect(PDO $pdo, string $who, string $table, string $privilege): bool
    {
        return (bool) self::value($pdo, "SELECT has_table_privilege('$who', '$table', '$privilege')");
    }

    protected function canOnColumn(PDO $pdo, string $who, string $table, string $column, string $privilege): bool
    {
        return (bool) self::value($pdo, "SELECT has_column_privilege('$who', '$table', '$column', '$privilege')");
    }

    protected function roleWorksAtOnce(PDO $pdo, string $member, string $role): bool
    {
        return (bool) self::value($pdo, "SELECT pg_has_role('$member', '$role', 'USAGE')");
    }

    protected function canLogin(PDO $pdo, string $who): bool
    {
        return (bool) self::value($pdo, "SELECT rolcanlogin FROM pg_roles WHERE rolname = '$who'");
    }

    protected function createAs(PDO $pdo, string $creator, string $table): void
    {
        $pdo->exec("SET ROLE $creator; CREATE TABLE " . self::SCHEMA . ".$table (id integer); RESET ROLE");
    }

    public function ownerOf(string $schema, Role $owner): ChangeOwner
    {
        return new ChangeOwner($schema, $owner);
    }
}
