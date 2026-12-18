<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;

/** Skipped unless PREPARER_MYSQL_DSN is set. */
final class MySqlDdlTest extends DdlResultsTestCase
{
    protected static function connect(): ?PDO
    {
        $dsn = getenv('PREPARER_MYSQL_DSN');

        return $dsn === false || $dsn === '' ? null : new PDO($dsn);
    }

    protected static function prepare(PDO $pdo): void
    {
        $pdo->exec('DROP VIEW IF EXISTS ddl_rich; DROP TABLE IF EXISTS ddl_orders, ddl_users, ddl_copy, ddl_people');
    }
}
