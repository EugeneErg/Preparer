<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use DateTimeImmutable;
use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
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
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Secret;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\View;
use EugeneErg\Preparer\Type\AbstractType;

/**
 * Users, roles and rights in the string syntax: the same objects as CreateUser, Grant… (docs/access.md).
 * A password is always a Secret: written in the string or bound (:pw), it is printed as ***.
 *
 * @internal
 */
final class AccessBuilder
{
    public function __construct(private readonly Tree $tree)
    {
    }

    public function statement(Node $node): AccessStatement
    {
        return match ($node->name) {
            'createUser' => $this->createUser($node),
            'alterUser' => $this->alterUser($node),
            'dropUser' => new DropUser(
                $this->nonEmpty(array_map(fn (Node $a): User|Role => $this->account($a, $this->isUser($node)), $this->tree->all($node, 'account')), $node),
                $node->get('ifExists') !== null,
            ),
            'renameUser' => $this->rename($node),
            'grant' => $this->grant($node),
            'revoke' => $this->revoke($node),
            'changeOwner' => $this->changeOwner($node),
            default => throw $this->tree->error($node, 'Unexpected ' . $node->name . '.'),
        };
    }

    private function createUser(Node $node): AccessStatement
    {
        $account = $this->tree->first($node, 'account');
        $options = $this->options($node);

        if (!$this->isUser($node)) {
            if ($options !== ['login' => false] && $options !== []) {
                throw $this->tree->error($node, 'A role has no password or limits here: create a USER to log in.');
            }

            $role = $this->account($account, false);

            return new CreateRole($role instanceof Role ? $role : new Role($role->name, $role->host), $node->get('ifNotExists') !== null);
        }

        if (isset($options['login']) || isset($options['locked'])) {
            throw $this->tree->error($node, 'A new user can log in; lock it with ALTER USER … NOLOGIN.');
        }

        if (array_key_exists('limit', $options) && $options['limit'] === null) {
            // a new user has no limit unless told: CONNECTION LIMIT NULL would be a second spelling of nothing
            $this->tree->canonical($node, 'no CONNECTION LIMIT: a new user has none unless given one');
        }

        $user = $this->account($account, true);

        return new CreateUser(
            $user instanceof User ? $user : new User($user->name, $user->host),
            $options['password'] ?? null,
            $node->get('ifNotExists') !== null,
            $options['limit'] ?? null,
            $options['until'] ?? null,
            $options['superuser'] ?? false,
        );
    }

    private function alterUser(Node $node): AlterUser
    {
        $alter = new AlterUser($this->account($this->tree->first($node, 'account'), $this->isUser($node)));
        $options = $this->options($node);

        if (isset($options['until']) || isset($options['superuser'])) {
            throw $this->tree->error($node, 'ALTER USER changes the password, the connection limit and whether it can log in.');
        }

        if (isset($options['password'])) {
            $alter->password($options['password']);
        }

        if (array_key_exists('limit', $options)) {
            $alter->connectionLimit($options['limit']);
        }

        if (isset($options['login'])) {
            $alter->canLogin($options['login']);
        }

        return $alter;
    }

    /** @return array{password?: Secret, limit?: int|null, until?: DateTimeImmutable, superuser?: bool, login?: bool, locked?: bool} */
    private function options(Node $node): array
    {
        $options = [];

        foreach ($node->children as $option) {
            if ($option instanceof Token) {
                if (in_array($option->name, ['lock', 'unlock'], true)) {
                    $this->tree->canonical($option, $option->name === 'lock' ? 'NOLOGIN' : 'LOGIN');
                }

                match ($option->name) {
                    'superuser' => $options['superuser'] = true,
                    'login', 'unlock' => $options['login'] = true,
                    'nologin', 'lock' => $options['login'] = false,
                    default => null,
                };
                continue;
            }

            if ($option->name === 'password' && preg_match('/^\s*identified\b/i', $option->text)) {
                $this->tree->canonical($option, "PASSWORD '…'");
            }

            if ($option->name === 'limit' && preg_match('/^\s*max_user_connections\b/i', $option->text)) {
                $this->tree->canonical($option, 'CONNECTION LIMIT n (-1: no limit)');
            }

            $number = $option->name === 'limit' && $option->get('noLimit') === null ? (int) trim($this->tree->token($option, 'number')->value) : null;

            if ($number === 0 || $number === -1) {
                // 0 is no limit in MySQL and no connections in PostgreSQL, -1 no limit in PostgreSQL: magic numbers
                $this->tree->canonical($option, 'CONNECTION LIMIT NULL for no limit, NOLOGIN for no connections');
            }

            if ($number !== null && $number < -1) {
                throw $this->tree->error($option, 'A connection limit is at least 1, or NULL for none.');
            }

            match ($option->name) {
                'password' => $options['password'] = $this->secret($option),
                // NULL is no limit, as null in objects; -1 and 0 only in a database's own text
                'limit' => $options['limit'] = $number === null || $number <= 0 ? null : $number,
                'validUntil' => $options['until'] = new DateTimeImmutable($this->text($this->tree->first($option, 'string'))),
                default => null,
            };
        }

        return $options;
    }

    private function secret(Node $option): Secret
    {
        if (($param = $this->tree->first($option, 'param', false)) !== null) {
            $name = $this->tree->token($param, 'param')->groups['name'] ?? '';
            $value = $this->tree->binding($name) ?? throw $this->tree->error($param, sprintf('No value for :%s: pass it in the bindings.', $name));

            return $value instanceof Secret ? $value : Secret::of(is_int($value) ? $value : (string) $value);
        }

        return Secret::of($this->text($this->tree->first($option, 'string')));
    }

    private function rename(Node $node): RenameUser
    {
        if (preg_match('/^\s*rename\b/i', $node->text)) {
            $this->tree->canonical($node, 'ALTER USER name RENAME TO new_name');
        }

        $accounts = $this->tree->all($node, 'account');
        $who = $this->account($accounts[0], $this->isUser($node));
        $new = $this->account($accounts[1], $this->isUser($node));

        if ($new->host !== $who->host) {
            throw $this->tree->error($accounts[1], 'A new name keeps the host: RENAME USER changes the name only.');
        }

        return new RenameUser($who, $new->name);
    }

    private function grant(Node $node): AccessStatement
    {
        $to = $this->grantees($this->tree->first($node, 'grantees'));
        $with = array_map(static fn (Token $t): string => $t->name, array_values(array_filter(
            ($options = $this->tree->first($node, 'withOptions', false)) === null ? [] : $options->children,
            static fn ($c): bool => $c instanceof Token,
        )));

        if (preg_match('/\badmin\s+true\b/i', $node->text)) {
            $this->tree->canonical($node, 'WITH ADMIN OPTION');
        }

        if (($roles = $this->tree->first($node, 'roles', false)) !== null) {
            if (in_array('grantOption', $with, true)) {
                throw $this->tree->error($node, 'A role is given on WITH ADMIN OPTION, rights WITH GRANT OPTION.');
            }

            return new GrantRole(
                $this->roles($roles),
                $this->members($to, $node),
                in_array('adminOption', $with, true),
                !in_array('inheritFalse', $with, true),
            );
        }

        if (array_diff($with, ['grantOption']) !== []) {
            throw $this->tree->error($node, 'Rights are given WITH GRANT OPTION; ADMIN and INHERIT are for roles.');
        }

        [$privileges, $on] = $this->rights($node);

        return new Grant($privileges, $on, $to, in_array('grantOption', $with, true));
    }

    private function revoke(Node $node): AccessStatement
    {
        $from = $this->grantees($this->tree->first($node, 'grantees'));
        $option = $node->get('optionOnly');
        $admin = $option instanceof Token && stripos($option->value, 'admin') !== false;

        if (($roles = $this->tree->first($node, 'roles', false)) !== null) {
            if ($node->get('cascade') !== null || $node->get('ifGranted') !== null || ($option !== null && !$admin)) {
                throw $this->tree->error($node, 'A role is taken back plainly, or its ADMIN OPTION FOR.');
            }

            return new RevokeRole($this->roles($roles), $this->members($from, $node), $admin);
        }

        if ($admin) {
            throw $this->tree->error($node, 'ADMIN OPTION is for roles; rights have GRANT OPTION.');
        }

        [$privileges, $on] = $this->rights($node);

        return new Revoke($privileges, $on, $from, $option !== null, $node->get('cascade') !== null, $node->get('ifGranted') !== null);
    }

    /** @return array{non-empty-list<Privilege>, Table|View|non-empty-list<AbstractType>|TablesOf} */
    private function rights(Node $node): array
    {
        $list = $this->tree->first($node, 'privileges');
        $on = $this->target($node);

        if ($list->get('all') !== null) {
            return [Privilege::all(), $on];
        }

        $privileges = [];
        $columns = null;

        foreach ($this->tree->all($list, 'privilege') as $privilege) {
            $privileges[] = Privilege::from(strtoupper(trim($this->tree->token($privilege, 'right')->value)));
            $names = ($names = $this->tree->first($privilege, 'nameList', false)) === null
                ? null
                : array_map(fn (Token $t): string => $this->tree->unquote($t->value), $this->tree->tokens($names, 'name'));

            if ($columns !== null && $names !== $columns || ($columns === null && $privileges !== [$privileges[0]] && $names !== null)) {
                throw $this->tree->error($privilege, 'Rights on columns name the same columns for every right in one statement.');
            }

            $columns ??= $names;
        }

        if ($columns === null) {
            return [$this->nonEmpty($privileges, $list), $on];
        }

        if (!$on instanceof Table) {
            throw $this->tree->error($node, 'Rights on columns are given on a table.');
        }

        return [$this->nonEmpty($privileges, $list), $this->nonEmpty(array_map(
            static fn (string $c): AbstractType => $on->getColumns() === [] ? AbstractType::of(new Field($on, $c, SqlType::Unknown)) : $on->__get($c),
            $columns,
        ), $list)];
    }

    private function target(Node $node): Table|View|TablesOf
    {
        if (($existing = $this->tree->first($node, 'existing', false)) !== null) {
            return TablesOf::existing($this->name($existing));
        }

        if (($always = $this->tree->first($node, 'always', false)) !== null) {
            $creators = ($list = $this->tree->first($always, 'creators', false)) === null ? [] : $this->grantees($list);

            return TablesOf::always($this->name($always), ...$creators);
        }

        $target = $this->tree->first($node, 'ddlTarget');
        $first = $target->children[0];

        if ($first instanceof Token && $first->name === 'object') {
            $object = $this->tree->object($first);

            return $object instanceof Table || $object instanceof View ? $object : throw $this->tree->error($target, 'Rights are on a table or a view.');
        }

        $names = array_map(fn (Token $t): string => $this->tree->unquote($t->value), $this->tree->tokens($target, 'name'));

        return count($names) === 2 ? new Table($names[1], $names[0]) : new Table($names[0]);
    }

    private function changeOwner(Node $node): ChangeOwner
    {
        $kind = strtolower((string) preg_replace('/\s+/', ' ', trim($this->tree->token($node, 'kind')->value)));
        $target = $this->tree->first($node, 'ddlTarget');
        $owner = $this->account($this->tree->first($node, 'account'), false);
        $first = $target->children[0];
        $object = $first instanceof Token && $first->name === 'object' ? $this->tree->object($first) : null;
        $names = array_map(fn (Token $t): string => $this->tree->unquote($t->value), $this->tree->tokens($target, 'name'));
        [$name, $schema] = count($names) === 2 ? [$names[1], $names[0]] : [$names[0] ?? '', null];

        $what = match ($kind) {
            'schema' => $name,
            'table' => $object instanceof Table ? $object : new Table($name, $schema),
            default => $object instanceof View ? $object : new View($name, (new \EugeneErg\Preparer\Query\SelectQuery())->select([]), $schema, $kind === 'materialized view'),
        };

        return new ChangeOwner($what, $owner);
    }

    // ------------------------------------------------------------ accounts

    private function account(Node $node, bool $user): User|Role
    {
        $grantee = $this->grantee($node);

        return match (true) {
            $grantee instanceof User, $grantee instanceof Role => $grantee,
            default => throw $this->tree->error($node, 'PUBLIC is everyone, not a user or a role.'),
        };
    }

    private function grantee(Node $node): Grantee
    {
        $first = $node->children[0];

        if ($first instanceof Token && $first->name === 'object') {
            $object = $this->tree->object($first);

            return $object instanceof Grantee ? $object : throw $this->tree->error($node, 'A user or a role is expected here.');
        }

        if ($first instanceof Token && $first->name === 'public') {
            return new Everyone();
        }

        $parts = array_values(array_filter($node->children, static fn ($c): bool => !($c instanceof Token && $c->value === '@')));
        $name = $parts[0] instanceof Node ? $this->text($parts[0]) : $this->tree->unquote($parts[0]->value);
        $hostNode = $this->tree->first($node, 'host', false);
        $host = null;

        if ($hostNode !== null) {
            $hostPart = $hostNode->children[0];
            $host = $hostPart instanceof Node ? $this->text($hostPart) : $this->tree->unquote($hostPart->value);
        }

        // Which it is matters only for CREATE / DROP; elsewhere a name is a name.
        return new Role($name, $host);
    }

    /** @return non-empty-list<Grantee> */
    private function grantees(Node $list): array
    {
        return $this->nonEmpty(array_map(fn (Node $n): Grantee => $this->grantee($n), $this->tree->all($list, 'account')), $list);
    }

    /** @return non-empty-list<Role> */
    private function roles(Node $list): array
    {
        return $this->nonEmpty(array_map(fn (Node $a): Role => (fn (User|Role $r): Role => $r instanceof Role ? $r : new Role($r->name, $r->host))($this->account($a, false)), $this->tree->all($list, 'account')), $list);
    }

    /**
     * @param non-empty-list<Grantee> $grantees
     * @return non-empty-list<User|Role>
     */
    private function members(array $grantees, Node $at): array
    {
        return $this->nonEmpty(array_map(
            fn (Grantee $g): User|Role => $g instanceof User || $g instanceof Role ? $g : throw $this->tree->error($at, 'A role is given to users and roles, not to PUBLIC.'),
            $grantees,
        ), $at);
    }

    private function isUser(Node $node): bool
    {
        return strtolower(trim($this->tree->token($node, 'kind')->value)) === 'user';
    }

    private function name(Node $node): string
    {
        $names = $this->tree->tokens($node, 'name');

        return $this->tree->unquote(($names[0] ?? throw $this->tree->error($node, 'A name is expected.'))->value);
    }

    private function text(Node $string): string
    {
        return str_replace("''", "'", $this->tree->token($string, 'string')->groups['value'] ?? '');
    }

    /**
     * @template T
     * @param list<T> $items
     * @return non-empty-list<T>
     */
    private function nonEmpty(array $items, Node $at): array
    {
        return $items === [] ? throw $this->tree->error($at, 'Something is missing here.') : $items;
    }
}
