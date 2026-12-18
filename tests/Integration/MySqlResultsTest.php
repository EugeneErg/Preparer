<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Compiler\Compiler;
use EugeneErg\Preparer\Compiler\MySqlCompiler;
use PDO;

/**
 * Skipped unless PREPARER_MYSQL_DSN is set (a database the test may fill), e.g.
 * PREPARER_MYSQL_DSN="mysql:host=localhost;dbname=preparer_test;user=test;password=test"
 * PREPARER_MYSQL_VERSION defaults to the server's own version.
 */
final class MySqlResultsTest extends ResultsTestCase
{
    private static string $version = '8.0.19';

    protected static function connect(): ?PDO
    {
        $dsn = getenv('PREPARER_MYSQL_DSN');

        if ($dsn === false || $dsn === '') {
            return null;
        }

        $pdo = new PDO($dsn);
        $version = getenv('PREPARER_MYSQL_VERSION');
        $server = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        self::$version = $version !== false && $version !== ''
            ? $version
            : (string) preg_replace('/-.*/', '', is_string($server) ? $server : '8.0.19');

        return $pdo;
    }

    protected static function createTables(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            DROP TABLE IF EXISTS users, orders, payments, order_items, employees, clients, partners, events;
            CREATE TABLE users (id integer, name text);
            CREATE TABLE orders (id integer, user_id integer, total decimal(10, 0), status text, created_at text);
            CREATE TABLE payments (id integer, user_id integer);
            CREATE TABLE order_items (order_id integer, product_id integer);
            CREATE TABLE employees (id integer, name text, boss_id integer);
            CREATE TABLE clients (name text, email text);
            CREATE TABLE partners (name text, inn text);
            CREATE TABLE events (id integer, at datetime);
            SQL);
    }

    protected function compiler(): Compiler
    {
        return new MySqlCompiler(self::$version);
    }
}
