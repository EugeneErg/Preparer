<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Access;

use EugeneErg\Preparer\Access\AccessStatement;
use EugeneErg\Preparer\Access\AlterUser;
use EugeneErg\Preparer\Access\ChangeOwner;
use EugeneErg\Preparer\Access\CreateRole;
use EugeneErg\Preparer\Access\CreateUser;
use EugeneErg\Preparer\Access\DropUser;
use EugeneErg\Preparer\Access\Grant;
use EugeneErg\Preparer\Access\GrantRole;
use EugeneErg\Preparer\Access\Grantee;
use EugeneErg\Preparer\Access\Privilege;
use EugeneErg\Preparer\Access\RenameUser;
use EugeneErg\Preparer\Access\Revoke;
use EugeneErg\Preparer\Access\RevokeRole;
use EugeneErg\Preparer\Access\Role;
use EugeneErg\Preparer\Access\TablesOf;
use EugeneErg\Preparer\Access\User;
use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Dialect\Spelling;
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
 * Users, roles and rights in the database (docs/access.md). Where the databases mean different things by
 * the same words, the meaning of the API is kept — by other statements where possible, by a refusal
 * (E15) where not.
 *
 * @internal
 */
abstract class StandardAccess
{
    /** @var list<string> secrets as written into the statements */
    private array $secrets = [];

    public function __construct(protected readonly Spelling $spelling)
    {
    }

    public function write(AccessStatement $statement): CompiledQuery
    {
        $this->secrets = [];
        $statements = match (true) {
            $statement instanceof CreateUser => $this->createUser($statement),
            $statement instanceof CreateRole => $this->createRole($statement),
            $statement instanceof AlterUser => $statement->password === null && $statement->connectionLimit === null && $statement->canLogin === null
                ? throw new InvalidArgumentException('AlterUser changes nothing.')
                : [$this->alterUser($statement)],
            $statement instanceof DropUser => [$this->dropUser($statement)],
            $statement instanceof RenameUser => [$this->renameUser($statement)],
            $statement instanceof Grant => $this->grant($statement),
            $statement instanceof Revoke => $this->revoke($statement),
            $statement instanceof GrantRole => $this->grantRole($statement),
            $statement instanceof RevokeRole => [$this->revokeRole($statement)],
            $statement instanceof ChangeOwner => [$this->changeOwner($statement)],
            default => throw new LogicException('Unknown statement ' . $statement::class),
        };

        return CompiledQuery::ofStatements($statements, $this->secrets, $this->spelling->literal(...));
    }

    // ---------------------------------------------------------------- users and roles

    private function dropUser(DropUser $drop): string
    {
        $names = implode(', ', array_map(fn (Grantee $g): string => $this->grantee($g), $drop->who));

        return 'DROP ' . $this->account() . ' ' . ($drop->ifExists ? 'IF EXISTS ' : '') . $names;
    }

    /** The same account under its new name. */
    protected function renamed(RenameUser $rename): Grantee
    {
        $who = $rename->who;

        return $who instanceof User ? new User($rename->newName, $who->host) : new Role($rename->newName, $who->host);
    }

    // ---------------------------------------------------------------- rights on tables

    /** @return non-empty-list<string> */
    private function grant(Grant $grant): array
    {
        $to = $this->grantees($grant->to->toArray());
        $rights = $this->rights($grant->privileges, $grant->on);

        $this->checkGrant($grant);
        $option = $grant->withGrantOption ? ' WITH GRANT OPTION' : '';
        $statements = [];

        foreach ($this->targets($grant->on) as $target) {
            $statements[] = 'GRANT ' . $rights . ' ON ' . $target . ' TO ' . $to . $option;
        }

        if ($grant->on instanceof TablesOf && $grant->on->future) {
            array_push($statements, ...$this->ofFutureTables($grant->on, 'GRANT ' . $rights . ' ON TABLES TO ' . $to . $option));
        }

        return $statements;
    }

    /** @return non-empty-list<string> */
    private function revoke(Revoke $revoke): array
    {
        $from = $this->grantees($revoke->from->toArray());
        $rights = $this->rights($revoke->privileges, $revoke->on);
        $this->checkRevoke($revoke);
        $head = 'REVOKE ' . $this->ifGranted($revoke) . ($revoke->grantOptionOnly ? 'GRANT OPTION FOR ' : '');
        $tail = $revoke->cascade ? ' CASCADE' : '';
        $statements = [];

        foreach ($this->targets($revoke->on) as $target) {
            $statements[] = $head . $rights . ' ON ' . $target . ' FROM ' . $from . $tail;
        }

        if ($revoke->on instanceof TablesOf && $revoke->on->future) {
            array_push($statements, ...$this->ofFutureTables($revoke->on, $head . $rights . ' ON TABLES FROM ' . $from . $tail));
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
            $this->checkPrivilege($privilege);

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
            return [$this->allTables($on)];
        }

        $object = is_array($on) ? $this->columns($on)[0] : $on;

        return ['TABLE ' . $this->name($object)];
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
            $names[$field->name] = $this->spelling->quote($field->name);
        }

        if ($table === null) {
            throw new InvalidArgumentException('No columns given.');
        }

        return [$table, implode(', ', $names)];
    }

    // ---------------------------------------------------------------- roles of users

    private function revokeRole(RevokeRole $revoke): string
    {
        $this->checkRevokeRole($revoke);

        return 'REVOKE ' . ($revoke->adminOptionOnly ? 'ADMIN OPTION FOR ' : '')
            . $this->grantees($revoke->roles) . ' FROM ' . $this->grantees($revoke->from);
    }

    // ---------------------------------------------------------------- names

    /** @param list<Grantee> $grantees */
    protected function grantees(array $grantees): string
    {
        if ($grantees === []) {
            throw new InvalidArgumentException('No one to give to or take from.');
        }

        return implode(', ', array_map(fn (Grantee $g): string => $this->grantee($g), $grantees));
    }

    protected function name(Table|View $object): string
    {
        return ($object->getSchema() === null ? '' : $this->spelling->quote($object->getSchema()) . '.') . $this->spelling->quote($object->getName());
    }

    protected function secret(Secret $secret): string
    {
        $text = $this->spelling->literal($secret->reveal());
        $this->secrets[] = $text;

        return $text;
    }

    protected function refuse(string $message): never
    {
        throw new PlacementException(PlacementError::FeatureNotSupported, $message);
    }

    // ---------------------------------------------------------------- what a database cannot do it refuses

    protected function checkGrant(Grant $grant): void
    {
    }

    protected function checkRevoke(Revoke $revoke): void
    {
    }

    protected function checkRevokeRole(RevokeRole $revoke): void
    {
    }

    protected function checkPrivilege(Privilege $privilege): void
    {
    }

    // ---------------------------------------------------------------- words each database has its own

    /** @return non-empty-list<string> */
    abstract protected function createUser(CreateUser $create): array;

    /** @return non-empty-list<string> */
    abstract protected function createRole(CreateRole $create): array;

    abstract protected function alterUser(AlterUser $alter): string;

    abstract protected function renameUser(RenameUser $rename): string;

    /** What DROP says of a user and of a role. */
    abstract protected function account(): string;

    /** "IF EXISTS " of a right that may not be there, where REVOKE fails without it. */
    abstract protected function ifGranted(Revoke $revoke): string;

    /** All tables of a schema, after ON. */
    abstract protected function allTables(TablesOf $on): string;

    /**
     * Statements for the tables made later, where allTables() is of those there are now.
     *
     * @return list<string>
     */
    abstract protected function ofFutureTables(TablesOf $on, string $action): array;

    /** @return non-empty-list<string> */
    abstract protected function grantRole(GrantRole $grant): array;

    abstract protected function changeOwner(ChangeOwner $change): string;

    abstract protected function grantee(Grantee $grantee): string;
}
