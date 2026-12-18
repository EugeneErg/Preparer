<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Compiler\Compiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use PDO;

/**
 * Skipped unless PREPARER_PG_DSN is set, e.g.
 * PREPARER_PG_DSN="pgsql:host=localhost;dbname=test;user=test;password=test"
 */
final class PostgresResultsTest extends ResultsTestCase
{
    protected static function connect(): ?PDO
    {
        $dsn = getenv('PREPARER_PG_DSN');

        return $dsn === false || $dsn === '' ? null : new PDO($dsn);
    }

    protected static function createTables(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            DROP SCHEMA IF EXISTS preparer_test CASCADE;
            CREATE SCHEMA preparer_test;
            SET search_path TO preparer_test;
            CREATE TABLE users (id integer, name text);
            CREATE TABLE orders (id integer, user_id integer, total numeric, status text, created_at text);
            CREATE TABLE payments (id integer, user_id integer);
            CREATE TABLE order_items (order_id integer, product_id integer);
            CREATE TABLE employees (id integer, name text, boss_id integer);
            CREATE TABLE clients (name text, email text);
            CREATE TABLE partners (name text, inn text);
            CREATE TABLE events (id integer, at timestamp);
            SQL);
    }

    protected function compiler(): Compiler
    {
        return new PostgresCompiler();
    }
}
