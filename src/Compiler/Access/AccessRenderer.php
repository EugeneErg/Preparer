<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Access;

use DateTimeInterface;
use EugeneErg\Preparer\Access\AccessStatement;
use EugeneErg\Preparer\Access\AlterUser;
use EugeneErg\Preparer\Access\ChangeOwner;
use EugeneErg\Preparer\Access\CreateRole;
use EugeneErg\Preparer\Access\CreateUser;
use EugeneErg\Preparer\Access\DropUser;
use EugeneErg\Preparer\Access\Everyone;
use EugeneErg\Preparer\Access\Grant;
use EugeneErg\Preparer\Access\Grantee;
use EugeneErg\Preparer\Access\GrantRole;
use EugeneErg\Preparer\Access\Privilege;
use EugeneErg\Preparer\Access\RenameUser;
use EugeneErg\Preparer\Access\Revoke;
use EugeneErg\Preparer\Access\RevokeRole;
use EugeneErg\Preparer\Access\Role;
use EugeneErg\Preparer\Access\TablesOf;
use EugeneErg\Preparer\Access\User;
use EugeneErg\Preparer\Compiler\Dialect\Dialect;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Secret;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\View;
use EugeneErg\Preparer\Type\AbstractType;
use InvalidArgumentException;
use LogicException;

/**
 * Users, roles and rights in the dialect (docs/access.md). Where the databases mean different things by
 * the same words, the meaning of the API is kept — by other statements where possible, by a refusal
 * (E15) where not.
 *
 * @internal
 */
final class AccessRenderer
{
    /** @var list<string> secrets as written into the statements */
    private array $secrets = [];

    public function __construct(private readonly Dialect $dialect)
    {
    }

    /** @return array{non-empty-list<string>, list<string>} the statements, and the secrets written in them */
    public function render(AccessStatement $statement): array
    {
        $this->secrets = [];
        $statements = match (true) {
            $statement instanceof CreateUser => $this->createUser($statement),
            $statement instanceof CreateRole => $this->createRole($statement),
            $statement instanceof AlterUser => [$this->alterUser($statement)],
            $statement instanceof DropUser => [$this->dropUser($statement)],
            $statement instanceof RenameUser => [$this->renameUser($statement)],
            $statement instanceof Grant => $this->grant($statement),
            $statement instanceof Revoke => $this->revoke($statement),
            $statement instanceof GrantRole => $this->grantRole($statement),
            $statement instanceof RevokeRole => [$this->revokeRole($statement)],
            $statement instanceof ChangeOwner => [$this->changeOwner($statement)],
            default => throw new LogicException('Unknown statement ' . $statement::class),
        };

        return [$statements, $this->secrets];
    }

    // ---------------------------------------------------------------- users and roles

    /** @return non-empty-list<string> */
    private function createUser(CreateUser $create): array
    {
        $who = $this->grantee($create->user);

        if (!$this->postgres()) {
            if ($create->validUntil !== null) {
                $this->refuse('An account valid until a date: MySQL can only expire the password, which still lets the user in.');
            }

            if ($create->superuser) {
                $this->refuse('SUPERUSER.');
            }

            return ['CREATE USER ' . ($create->ifNotExists ? 'IF NOT EXISTS ' : '') . $who
                . ($create->password === null ? '' : ' IDENTIFIED BY ' . $this->secret($create->password))
                . ($create->connectionLimit === null ? '' : ' WITH MAX_USER_CONNECTIONS ' . $create->connectionLimit)];
        }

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
            $options[] = 'VALID UNTIL ' . $this->dialect->literal($create->validUntil->format(DateTimeInterface::ATOM));
        }

        $sql = 'CREATE ROLE ' . $who . ' WITH ' . implode(' ', $options);

        return [$create->ifNotExists ? $this->unlessRoleExists($create->user, $sql) : $sql];
    }

    /** @return non-empty-list<string> */
    private function createRole(CreateRole $create): array
    {
        $who = $this->grantee($create->role);

        if (!$this->postgres()) {
            return ['CREATE ROLE ' . ($create->ifNotExists ? 'IF NOT EXISTS ' : '') . $who];
        }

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
            . $this->dialect->literal($who->name) . ') THEN ' . $sql . '; END IF; END ' . $tag;
    }

    private function alterUser(AlterUser $alter): string
    {
        $who = $this->grantee($alter->who);
        $postgres = $this->postgres();
        $options = [];

        if ($alter->password !== null) {
            $options[] = ($postgres ? 'PASSWORD ' : 'IDENTIFIED BY ') . $this->secret($alter->password);
        }

        if ($alter->connectionLimit !== null) {
            $limit = $alter->connectionLimit[0];
            $options[] = $postgres
                ? 'CONNECTION LIMIT ' . ($limit ?? -1)
                : 'WITH MAX_USER_CONNECTIONS ' . ($limit ?? 0);
        }

        if ($alter->canLogin !== null) {
            $options[] = $postgres
                ? ($alter->canLogin ? 'LOGIN' : 'NOLOGIN')
                : 'ACCOUNT ' . ($alter->canLogin ? 'UNLOCK' : 'LOCK');
        }

        if ($options === []) {
            throw new InvalidArgumentException('AlterUser changes nothing.');
        }

        return $postgres
            ? 'ALTER ROLE ' . $who . ' WITH ' . implode(' ', $options)
            : 'ALTER USER ' . $who . ' ' . implode(' ', $options);
    }

    private function dropUser(DropUser $drop): string
    {
        $names = implode(', ', array_map(fn (Grantee $g): string => $this->grantee($g), $drop->who));
        $keyword = $this->postgres() ? 'ROLE' : 'USER'; // MySQL drops roles with DROP USER too

        return 'DROP ' . $keyword . ' ' . ($drop->ifExists ? 'IF EXISTS ' : '') . $names;
    }

    private function renameUser(RenameUser $rename): string
    {
        $who = $rename->who;
        $new = $who instanceof User ? new User($rename->newName, $who->host) : new Role($rename->newName, $who->host);

        return $this->postgres()
            ? 'ALTER ROLE ' . $this->grantee($who) . ' RENAME TO ' . $this->grantee($new)
            : 'RENAME USER ' . $this->grantee($who) . ' TO ' . $this->grantee($new);
    }

    // ---------------------------------------------------------------- rights on tables

    /** @return non-empty-list<string> */
    private function grant(Grant $grant): array
    {
        $to = $this->grantees($grant->to->toArray());
        $rights = $this->rights($grant->privileges, $grant->on);

        if ($grant->withGrantOption && !$this->postgres()) {
            $this->refuse('WITH GRANT OPTION: in MySQL it covers every right the grantee holds on the object, not these.');
        }

        $option = $grant->withGrantOption ? ' WITH GRANT OPTION' : '';
        $statements = [];

        foreach ($this->targets($grant->on) as $target) {
            $statements[] = 'GRANT ' . $rights . ' ON ' . $target . ' TO ' . $to . $option;
        }

        if ($grant->on instanceof TablesOf && $grant->on->future && $this->postgres()) {
            $statements[] = $this->defaultPrivileges($grant->on, 'GRANT ' . $rights . ' ON TABLES TO ' . $to . $option);
        }

        return $statements;
    }

    /** @return non-empty-list<string> */
    private function revoke(Revoke $revoke): array
    {
        $from = $this->grantees($revoke->from->toArray());
        $rights = $this->rights($revoke->privileges, $revoke->on);
        $postgres = $this->postgres();

        if (!$postgres) {
            if ($revoke->grantOptionOnly) {
                $this->refuse('REVOKE GRANT OPTION FOR particular rights: in MySQL the option is not per right.');
            }

            if ($revoke->cascade) {
                $this->refuse('REVOKE … CASCADE.');
            }

            if ($revoke->ifGranted && !$this->dialect->atLeast('8.0.30')) {
                $this->refuse('REVOKE IF EXISTS: from MySQL 8.0.30.');
            }
        }

        $head = 'REVOKE ' . (!$postgres && $revoke->ifGranted ? 'IF EXISTS ' : '') . ($revoke->grantOptionOnly ? 'GRANT OPTION FOR ' : '');
        $tail = $revoke->cascade ? ' CASCADE' : '';
        $statements = [];

        foreach ($this->targets($revoke->on) as $target) {
            $statements[] = $head . $rights . ' ON ' . $target . ' FROM ' . $from . $tail;
        }

        if ($revoke->on instanceof TablesOf && $revoke->on->future && $postgres) {
            $statements[] = $this->defaultPrivileges($revoke->on, $head . $rights . ' ON TABLES FROM ' . $from . $tail);
        }

        return $statements;
    }

    /**
     * @param list<Privilege> $privileges
     * @param Table|View|list<AbstractType>|TablesOf $on
     */
    private function rights(array $privileges, Table|View|array|TablesOf $on): string
    {
        if ($privileges === []) {
            throw new InvalidArgumentException('No rights given.');
        }

        $columns = is_array($on) ? $this->columns($on)[1] : null;
        $rights = [];

        foreach (array_unique($privileges, SORT_REGULAR) as $privilege) {
            if ($privilege === Privilege::Truncate && !$this->postgres()) {
                $this->refuse('TRUNCATE: MySQL gives it only with DROP, the right to drop the table.');
            }

            if ($columns !== null && !$privilege->onColumns()) {
                throw new InvalidArgumentException(sprintf('%s is not given on columns, only on the whole table.', $privilege->value));
            }

            $rights[] = $privilege->value . ($columns === null ? '' : ' (' . $columns . ')');
        }

        return implode(', ', $rights);
    }

    /**
     * @param Table|View|list<AbstractType>|TablesOf $on
     * @return non-empty-list<string> what follows ON
     */
    private function targets(Table|View|array|TablesOf $on): array
    {
        if ($on instanceof TablesOf) {
            if (!$this->postgres()) {
                return $on->future
                    ? [$this->dialect->quote($on->schema) . '.*']
                    : $this->refuse('The tables of a schema as they are now: in MySQL schema.* takes future tables too. Use TablesOf::always().');
            }

            return ['ALL TABLES IN SCHEMA ' . $this->dialect->quote($on->schema)];
        }

        $object = is_array($on) ? $this->columns($on)[0] : $on;

        return ['TABLE ' . $this->name($object)];
    }

    /** PostgreSQL: rights for tables the creators make later. */
    private function defaultPrivileges(TablesOf $on, string $action): string
    {
        if ($on->creators === []) {
            $this->refuse('Rights on future tables: PostgreSQL gives them for tables that named roles create. Name them: TablesOf::always(\'schema\', $creator).');
        }

        return 'ALTER DEFAULT PRIVILEGES FOR ROLE ' . $this->grantees($on->creators)
            . ' IN SCHEMA ' . $this->dialect->quote($on->schema) . ' ' . $action;
    }

    /**
     * @param list<AbstractType> $values
     * @return array{Table, string} the table and its column list
     */
    private function columns(array $values): array
    {
        $table = null;
        $names = [];

        foreach ($values as $value) {
            $field = $value->expression;

            if (!$field instanceof Field || !$field->source instanceof Table || ($table !== null && $field->source !== $table)) {
                throw new InvalidArgumentException('Rights on columns take columns of one table: [$users->email, $users->name].');
            }

            $table = $field->source;
            $names[$field->name] = $this->dialect->quote($field->name);
        }

        if ($table === null) {
            throw new InvalidArgumentException('No columns given.');
        }

        return [$table, implode(', ', $names)];
    }

    // ---------------------------------------------------------------- roles of users

    /** @return non-empty-list<string> */
    private function grantRole(GrantRole $grant): array
    {
        $roles = $this->grantees($grant->roles);
        $to = $this->grantees($grant->to);

        if ($this->postgres()) {
            if (!$grant->inherit && !$this->dialect->atLeast('16')) {
                $this->refuse('A role switched on by its member only (INHERIT FALSE): from PostgreSQL 16.');
            }

            $with = array_filter([$grant->withAdminOption ? 'ADMIN TRUE' : null, $grant->inherit ? null : 'INHERIT FALSE']);

            if ($with === [] || !$this->dialect->atLeast('16')) {
                $with = $grant->withAdminOption ? ['ADMIN OPTION'] : [];
            }

            return ['GRANT ' . $roles . ' TO ' . $to . ($with === [] ? '' : ' WITH ' . implode(', ', $with))];
        }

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
            fn (Role $role): string => 'SELECT ' . $this->dialect->literal($this->grantee($role)),
            $roles,
        ));
        $user = $this->dialect->literal($member->name);
        $host = $this->dialect->literal($member->host ?? '%');

        return [
            'SET @preparer_roles = (SELECT GROUP_CONCAT(r SEPARATOR \', \') FROM ('
                . 'SELECT CONCAT(QUOTE(DEFAULT_ROLE_USER), \'@\', QUOTE(DEFAULT_ROLE_HOST)) AS r FROM mysql.default_roles '
                . 'WHERE USER = ' . $user . ' AND HOST = ' . $host . ' UNION ' . $added . ') AS preparer_roles)',
            'SET @preparer_sql = CONCAT(\'SET DEFAULT ROLE \', @preparer_roles, \' TO \', ' . $this->dialect->literal($this->grantee($member)) . ')',
            'PREPARE preparer_default_roles FROM @preparer_sql',
            'EXECUTE preparer_default_roles',
            'DEALLOCATE PREPARE preparer_default_roles',
            'SET @preparer_roles = NULL, @preparer_sql = NULL',
        ];
    }

    private function revokeRole(RevokeRole $revoke): string
    {
        if ($revoke->adminOptionOnly && !$this->postgres()) {
            $this->refuse('REVOKE ADMIN OPTION FOR a role.');
        }

        return 'REVOKE ' . ($revoke->adminOptionOnly ? 'ADMIN OPTION FOR ' : '')
            . $this->grantees($revoke->roles) . ' FROM ' . $this->grantees($revoke->from);
    }

    private function changeOwner(ChangeOwner $change): string
    {
        if (!$this->postgres()) {
            $this->refuse('An owner: MySQL objects have none.');
        }

        $object = $change->object;
        $what = match (true) {
            is_string($object) => 'SCHEMA ' . $this->dialect->quote($object),
            $object instanceof View => ($object->isMaterialized() ? 'MATERIALIZED VIEW ' : 'VIEW ') . $this->name($object),
            default => 'TABLE ' . $this->name($object),
        };

        return 'ALTER ' . $what . ' OWNER TO ' . $this->grantee($change->owner);
    }

    // ---------------------------------------------------------------- names

    /** @param list<Grantee> $grantees */
    private function grantees(array $grantees): string
    {
        if ($grantees === []) {
            throw new InvalidArgumentException('No one to give to or take from.');
        }

        return implode(', ', array_map(fn (Grantee $g): string => $this->grantee($g), $grantees));
    }

    private function grantee(Grantee $grantee): string
    {
        if ($grantee instanceof Everyone) {
            return $this->postgres() ? 'PUBLIC' : $this->refuse('PUBLIC: MySQL has no rights for everyone.');
        }

        if ($this->postgres()) {
            return $grantee->host === null
                ? $this->dialect->quote($grantee->name)
                : $this->refuse(sprintf('A host (%s): PostgreSQL limits addresses in pg_hba.conf, not in SQL.', $grantee->host));
        }

        return $this->dialect->literal($grantee->name) . '@' . $this->dialect->literal($grantee->host ?? '%');
    }

    private function name(Table|View $object): string
    {
        return ($object->getSchema() === null ? '' : $this->dialect->quote($object->getSchema()) . '.') . $this->dialect->quote($object->getName());
    }

    private function secret(Secret $secret): string
    {
        $text = $this->dialect->literal($secret->reveal());
        $this->secrets[] = $text;

        return $text;
    }

    private function postgres(): bool
    {
        return $this->dialect->family() === 'postgres';
    }

    private function refuse(string $message): never
    {
        throw new PlacementException(PlacementError::FeatureNotSupported, $message);
    }
}
