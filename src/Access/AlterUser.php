<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Access;

use EugeneErg\Preparer\Secret;

/**
 * Changes of an account; each method changes one thing, the others stay as they are.
 * canLogin(false): PostgreSQL NOLOGIN, MySQL ACCOUNT LOCK — in both the account stays with its
 * rights and cannot connect.
 */
final class AlterUser implements AccessStatement
{
    public ?Secret $password = null;

    /** @var array{int|null}|null [limit or null for none], null — unchanged */
    public ?array $connectionLimit = null;

    public ?bool $canLogin = null;

    public function __construct(public readonly User|Role $who)
    {
    }

    public function password(Secret $password): self
    {
        $this->password = $password;

        return $this;
    }

    /** At most $limit connections at a time; null: no limit. No connections at all is canLogin(false). */
    public function connectionLimit(?int $limit): self
    {
        $this->connectionLimit = [CreateUser::limit($limit)];

        return $this;
    }

    public function canLogin(bool $can): self
    {
        $this->canLogin = $can;

        return $this;
    }
}
