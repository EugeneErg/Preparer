<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Access;

/**
 * Every table and view of a schema (a MySQL database), in one of two meanings — the databases differ,
 * so the meaning is said, not guessed (docs/access.md, §3):
 * - existing(): the tables there now. PostgreSQL: ON ALL TABLES IN SCHEMA. MySQL has no such thing
 *   (schema.* takes future tables too): E15.
 * - always(): now and later. MySQL: ON schema.*. PostgreSQL: ON ALL TABLES IN SCHEMA, and default
 *   privileges for tables that the $creators will create — PostgreSQL attaches them to who creates.
 */
final readonly class TablesOf
{
    /** @param list<Grantee> $creators */
    private function __construct(public string $schema, public bool $future, public array $creators)
    {
    }

    public static function existing(string $schema): self
    {
        return new self($schema, false, []);
    }

    /** @param Grantee ...$creators PostgreSQL: whose new tables get the rights too (needed there) */
    public static function always(string $schema, Grantee ...$creators): self
    {
        return new self($schema, true, array_values($creators));
    }
}
