<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Access;

use EugeneErg\Preparer\Access\AlterUser;
use EugeneErg\Preparer\Access\ChangeOwner;
use EugeneErg\Preparer\Access\CreateRole;
use EugeneErg\Preparer\Access\CreateUser;
use EugeneErg\Preparer\Access\Everyone;
use EugeneErg\Preparer\Access\Grant;
use EugeneErg\Preparer\Access\GrantRole;
use EugeneErg\Preparer\Access\Grantee;
use EugeneErg\Preparer\Access\Privilege;
use EugeneErg\Preparer\Access\RenameUser;
use EugeneErg\Preparer\Access\Revoke;
use EugeneErg\Preparer\Access\RevokeRole;
use EugeneErg\Preparer\Access\Role;
use EugeneErg\Preparer\Access\TablesOf;

/**
 * Users, roles and rights of MySQL.
 *
 * @internal
 */
final class MySqlAccess extends StandardAccess
{
    /** Statements that clean up after others: run though those fail. */
    public const PUTS_BACK = ['DEALLOCATE PREPARE preparer_default_roles', 'SET @preparer_roles = NULL, @preparer_sql = NULL'];

    /** @return non-empty-list<string> */
    protected function createUser(CreateUser $create): array
    {
        if ($create->validUntil !== null) {
            $this->refuse('An account valid until a date: MySQL can only expire the password, which still lets the user in.');
        }

        if ($create->superuser) {
            $this->refuse('SUPERUSER.');
        }

        return ['CREATE USER ' . ($create->ifNotExists ? 'IF NOT EXISTS ' : '') . $this->grantee($create->user)
            . ($create->password === null ? '' : ' IDENTIFIED BY ' . $this->secret($create->password))
            . ($create->connectionLimit === null ? '' : ' WITH MAX_USER_CONNECTIONS ' . $create->connectionLimit)];
    }

    protected function createRole(CreateRole $create): array
    {
        return ['CREATE ROLE ' . ($create->ifNotExists ? 'IF NOT EXISTS ' : '') . $this->grantee($create->role)];
    }

    protected function alterUser(AlterUser $alter): string
    {
        $options = [];

        if ($alter->password !== null) {
            $options[] = 'IDENTIFIED BY ' . $this->secret($alter->password);
        }

        if ($alter->connectionLimit !== null) {
            $options[] = 'WITH MAX_USER_CONNECTIONS ' . ($alter->connectionLimit[0] ?? 0);
        }

        if ($alter->canLogin !== null) {
            $options[] = 'ACCOUNT ' . ($alter->canLogin ? 'UNLOCK' : 'LOCK');
        }

        return 'ALTER USER ' . $this->grantee($alter->who) . ' ' . implode(' ', $options);
    }

    protected function renameUser(RenameUser $rename): string
    {
        return 'RENAME USER ' . $this->grantee($rename->who) . ' TO ' . $this->grantee($this->renamed($rename));
    }

    /** MySQL drops roles with DROP USER too. */
    protected function account(): string
    {
        return 'USER';
    }

    protected function checkGrant(Grant $grant): void
    {
        if ($grant->withGrantOption) {
            $this->refuse('WITH GRANT OPTION: in MySQL it covers every right the grantee holds on the object, not these.');
        }
    }

    protected function checkRevoke(Revoke $revoke): void
    {
        if ($revoke->grantOptionOnly) {
            $this->refuse('REVOKE GRANT OPTION FOR particular rights: in MySQL the option is not per right.');
        }

        if ($revoke->cascade) {
            $this->refuse('REVOKE … CASCADE.');
        }

        if ($revoke->ifGranted && !$this->spelling->atLeast('8.0.30')) {
            $this->refuse('REVOKE IF EXISTS: from MySQL 8.0.30.');
        }
    }

    protected function checkRevokeRole(RevokeRole $revoke): void
    {
        if ($revoke->adminOptionOnly) {
            $this->refuse('REVOKE ADMIN OPTION FOR a role.');
        }
    }

    protected function checkPrivilege(Privilege $privilege): void
    {
        if ($privilege === Privilege::Truncate) {
            $this->refuse('TRUNCATE: MySQL gives it only with DROP, the right to drop the table.');
        }
    }

    protected function ifGranted(Revoke $revoke): string
    {
        return $revoke->ifGranted ? 'IF EXISTS ' : '';
    }

    protected function allTables(TablesOf $on): string
    {
        return $on->future
            ? $this->spelling->quote($on->schema) . '.*'
            : $this->refuse('The tables of a schema as they are now: in MySQL schema.* takes future tables too. Use TablesOf::always().');
    }

    /** schema.* is of them already. */
    protected function ofFutureTables(TablesOf $on, string $action): array
    {
        return [];
    }

    /** @return non-empty-list<string> */
    protected function grantRole(GrantRole $grant): array
    {
        $roles = $this->grantees($grant->roles);
        $to = $this->grantees($grant->to);

        $statements = ['GRANT ' . $roles . ' TO ' . $to . ($grant->withAdminOption ? ' WITH ADMIN OPTION' : '')];

        if ($grant->inherit) {
            foreach ($grant->to as $member) {
                array_push($statements, ...$this->addDefaultRoles($member, $grant->roles));
            }
        }

        return $statements;
    }

    /**
     * MySQL: the roles join the member's default roles. SET DEFAULT ROLE replaces the list and takes no
     * query, so the list is built in the database and the statement run from it.
     *
     * @param list<Role> $roles
     * @return list<string>
     */
    private function addDefaultRoles(Grantee $member, array $roles): array
    {
        $added = implode(' UNION ', array_map(
            fn (Role $role): string => 'SELECT ' . $this->spelling->literal($this->grantee($role)),
            $roles,
        ));
        $user = $this->spelling->literal($member->name);
        $host = $this->spelling->literal($member->host ?? '%');

        return [
            'SET @preparer_roles = (SELECT GROUP_CONCAT(r SEPARATOR \', \') FROM ('
                . 'SELECT CONCAT(QUOTE(DEFAULT_ROLE_USER), \'@\', QUOTE(DEFAULT_ROLE_HOST)) AS r FROM mysql.default_roles '
                . 'WHERE USER = ' . $user . ' AND HOST = ' . $host . ' UNION ' . $added . ') AS preparer_roles)',
            'SET @preparer_sql = CONCAT(\'SET DEFAULT ROLE \', @preparer_roles, \' TO \', ' . $this->spelling->literal($this->grantee($member)) . ')',
            'PREPARE preparer_default_roles FROM @preparer_sql',
            'EXECUTE preparer_default_roles',
            ...self::PUTS_BACK,
        ];
    }

    protected function changeOwner(ChangeOwner $change): string
    {
        $this->refuse('An owner: MySQL objects have none.');
    }

    protected function grantee(Grantee $grantee): string
    {
        return $grantee instanceof Everyone
            ? $this->refuse('PUBLIC: MySQL has no rights for everyone.')
            : $this->spelling->literal($grantee->name) . '@' . $this->spelling->literal($grantee->host ?? '%');
    }
}
