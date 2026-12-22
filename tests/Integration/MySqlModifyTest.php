<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Compiler\Compiler;
use EugeneErg\Preparer\Compiler\MySqlCompiler;
use PDO;

/** Skipped unless PREPARER_MYSQL_DSN is set. */
final class MySqlModifyTest extends ModifyResultsTestCase
{
    protected static function connect(): ?PDO
    {
        $dsn = getenv('PREPARER_MYSQL_DSN');

        return $dsn === false || $dsn === '' ? null : new PDO($dsn);
    }

    protected static function createTables(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            DROP TABLE IF EXISTS dml_users, dml_orders, dml_archive;
            CREATE TABLE dml_users (id integer, name text, orders_count integer DEFAULT 7);
            CREATE TABLE dml_orders (id integer, user_id integer, total decimal(10, 0), status text, user_name text);
            CREATE TABLE dml_archive (id integer, total decimal(10, 0));
            SQL);
    }

    protected function compiler(): Compiler
    {
        return new MySqlCompiler();
    }
}
