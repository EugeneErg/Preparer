<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Access;

use DateTimeInterface;
use EugeneErg\Preparer\Access\AlterUser;
use EugeneErg\Preparer\Access\ChangeOwner;
use EugeneErg\Preparer\Access\CreateRole;
use EugeneErg\Preparer\Access\CreateUser;
use EugeneErg\Preparer\Access\Everyone;
use EugeneErg\Preparer\Access\GrantRole;
use EugeneErg\Preparer\Access\Grantee;
use EugeneErg\Preparer\Access\RenameUser;
use EugeneErg\Preparer\Access\Revoke;
use EugeneErg\Preparer\Access\TablesOf;
use EugeneErg\Preparer\Source\View;

/**
 * Users, roles and rights of PostgreSQL.
 *
 * @internal
 */
final class PostgresAccess extends StandardAccess
{
    /** @return non-empty-list<string> */
    protected function createUser(CreateUser $create): array
    {
        $who = $this->grantee($create->user);

        $options = ['LOGIN'];

        if ($create->superuser) {
            $options[] = 'SUPERUSER';
        }

        if ($create->password !== null) {
            $options[] = 'PASSWORD ' . $this->secret($create->password);
        }

        if ($create->connectionLimit !== null) {
            $options[] = 'CONNECTION LIMIT ' . $create->connectionLimit;
        }

        if ($create->validUntil !== null) {
            $options[] = 'VALID UNTIL ' . $this->spelling->literal($create->validUntil->format(DateTimeInterface::ATOM));
        }

        $sql = 'CREATE ROLE ' . $who . ' WITH ' . implode(' ', $options);

        return [$create->ifNotExists ? $this->unlessRoleExists($create->user, $sql) : $sql];
    }

    /** @return non-empty-list<string> */
    protected function createRole(CreateRole $create): array
    {
        $who = $this->grantee($create->role);

        $sql = 'CREATE ROLE ' . $who . ' WITH NOLOGIN';

        return [$create->ifNotExists ? $this->unlessRoleExists($create->role, $sql) : $sql];
    }

    /** PostgreSQL has no CREATE ROLE IF NOT EXISTS: the same in a DO block. */
    private function unlessRoleExists(Grantee $who, string $sql): string
    {
        $tag = '$preparer$';

        for ($i = 1; str_contains($sql, $tag); ++$i) {
            $tag = '$preparer' . $i . '$';
        }

        return 'DO ' . $tag . ' BEGIN IF NOT EXISTS (SELECT FROM pg_catalog.pg_roles WHERE rolname = '
            . $this->spelling->literal($who->name) . ') THEN ' . $sql . '; END IF; END ' . $tag;
    }

    protected function alterUser(AlterUser $alter): string
    {
        $options = [];

        if ($alter->password !== null) {
            $options[] = 'PASSWORD ' . $this->secret($alter->password);
        }

        if ($alter->connectionLimit !== null) {
            $options[] = 'CONNECTION LIMIT ' . ($alter->connectionLimit[0] ?? -1);
        }

        if ($alter->canLogin !== null) {
            $options[] = $alter->canLogin ? 'LOGIN' : 'NOLOGIN';
        }

        return 'ALTER ROLE ' . $this->grantee($alter->who) . ' WITH ' . implode(' ', $options);
    }

    protected function renameUser(RenameUser $rename): string
    {
        return 'ALTER ROLE ' . $this->grantee($rename->who) . ' RENAME TO ' . $this->grantee($this->renamed($rename));
    }

    protected function account(): string
    {
        return 'ROLE';
    }

    /** What was not granted is taken away without an error. */
    protected function ifGranted(Revoke $revoke): string
    {
        return '';
    }

    protected function allTables(TablesOf $on): string
    {
        return 'ALL TABLES IN SCHEMA ' . $this->spelling->quote($on->schema);
    }

    protected function ofFutureTables(TablesOf $on, string $action): array
    {
        if ($on->creators === []) {
            $this->refuse('Rights on future tables: PostgreSQL gives them for tables that named roles create. Name them: TablesOf::always(\'schema\', $creator).');
        }

        return ['ALTER DEFAULT PRIVILEGES FOR ROLE ' . $this->grantees($on->creators)
            . ' IN SCHEMA ' . $this->spelling->quote($on->schema) . ' ' . $action];
    }

    /** @return non-empty-list<string> */
    protected function grantRole(GrantRole $grant): array
    {
        $roles = $this->grantees($grant->roles);
        $to = $this->grantees($grant->to);

        if (!$grant->inherit && !$this->spelling->atLeast('16')) {
            $this->refuse('A role switched on by its member only (INHERIT FALSE): from PostgreSQL 16.');
        }

        $with = array_filter([$grant->withAdminOption ? 'ADMIN TRUE' : null, $grant->inherit ? null : 'INHERIT FALSE']);

        if ($with === [] || !$this->spelling->atLeast('16')) {
            $with = $grant->withAdminOption ? ['ADMIN OPTION'] : [];
        }

        return ['GRANT ' . $roles . ' TO ' . $to . ($with === [] ? '' : ' WITH ' . implode(', ', $with))];
    }

    protected function changeOwner(ChangeOwner $change): string
    {
        $object = $change->object;
        $what = match (true) {
            is_string($object) => 'SCHEMA ' . $this->spelling->quote($object),
            $object instanceof View => ($object->isMaterialized() ? 'MATERIALIZED VIEW ' : 'VIEW ') . $this->name($object),
            default => 'TABLE ' . $this->name($object),
        };

        return 'ALTER ' . $what . ' OWNER TO ' . $this->grantee($change->owner);
    }

    protected function grantee(Grantee $grantee): string
    {
        return match (true) {
            $grantee instanceof Everyone => 'PUBLIC',
            $grantee->host === null => $this->spelling->quote($grantee->name),
            default => $this->refuse(sprintf('A host (%s): PostgreSQL limits addresses in pg_hba.conf, not in SQL.', $grantee->host)),
        };
    }
}
