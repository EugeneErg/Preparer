<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Compiler\Compiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use PDO;

/** Skipped unless PREPARER_PG_DSN is set. */
final class PostgresModifyTest extends ModifyResultsTestCase
{
    protected static function connect(): ?PDO
    {
        $dsn = getenv('PREPARER_PG_DSN');

        return $dsn === false || $dsn === '' ? null : new PDO($dsn);
    }

    protected static function createTables(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS preparer_dml;
            SET search_path TO preparer_dml;
            DROP TABLE IF EXISTS dml_users, dml_orders, dml_archive;
            CREATE TABLE dml_users (id integer, name text, orders_count integer DEFAULT 7);
            CREATE TABLE dml_orders (id integer, user_id integer, total numeric, status text, user_name text);
            CREATE TABLE dml_archive (id integer, total numeric);
            SQL);
    }

    protected function compiler(): Compiler
    {
        return new PostgresCompiler();
    }
}
