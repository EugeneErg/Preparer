<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;

/** Skipped unless PREPARER_PG_DSN is set. */
final class PostgresTypicalQueriesTest extends TypicalQueriesResultsTestCase
{
    protected static function connect(): ?PDO
    {
        $dsn = getenv('PREPARER_PG_DSN');

        return $dsn === false || $dsn === '' ? null : new PDO($dsn);
    }

    protected static function prepare(PDO $pdo): void
    {
        $pdo->exec('DROP SCHEMA IF EXISTS preparer_typical CASCADE; CREATE SCHEMA preparer_typical; SET search_path TO preparer_typical');
    }
}
