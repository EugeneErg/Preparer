<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;
use PDO;

/** Skipped unless PREPARER_PG_DSN is set. */
final class PostgresSchemaTest extends SchemaResultsTestCase
{
    protected static function connect(): ?PDO
    {
        $dsn = getenv('PREPARER_PG_DSN');

        return $dsn === false || $dsn === '' ? null : new PDO($dsn);
    }

    protected static function prepare(PDO $pdo): void
    {
        // citext (case-insensitive strings) is an extension; it lives in public
        $pdo->exec('CREATE EXTENSION IF NOT EXISTS citext; DROP SCHEMA IF EXISTS preparer_schema CASCADE;
            CREATE SCHEMA preparer_schema; SET search_path TO preparer_schema, public');
    }

    protected function otherIndex(): string
    {
        return "CREATE INDEX s_users_other ON s_users USING gin (to_tsvector('english', name))";
    }

    protected function handMade(): string
    {
        return 'CREATE TABLE s_hand (id serial PRIMARY KEY, name varchar NOT NULL, price numeric, tags text[],
            doc json, at timestamptz DEFAULT now(), lo integer, hi integer, CHECK (lo < hi))';
    }

    protected function checkHandMade(Table $table): void
    {
        $columns = $table->getColumns();
        self::assertKind(TypeKind::Integer, $table, 'id');
        self::assertTrue($columns['id']->primaryKey);
        self::assertNotNull($columns['id']->default); // serial: nextval of its own sequence, kept as written
        self::assertNull($columns['name']->type->length);
        self::assertKind(TypeKind::Raw, $table, 'price'); // numeric without precision
        self::assertKind(TypeKind::Array, $table, 'tags'); // text[] made by hand: an array of text, without a limit
        self::assertSame(TypeKind::String, $columns['tags']->type->element?->kind);
        self::assertNull($columns['tags']->type->length);
        self::assertTrue($columns['doc']->type->verbatim); // json keeps the text as written
        self::assertTrue($columns['at']->type->timeZone);
        self::assertCount(1, $table->getConstraints());
    }
}
