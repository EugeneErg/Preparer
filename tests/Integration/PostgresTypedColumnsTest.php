<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;

/** Skipped unless PREPARER_PG_DSN is set. */
final class PostgresTypedColumnsTest extends TypedColumnsResultsTestCase
{
    protected static function connect(): ?PDO
    {
        $dsn = getenv('PREPARER_PG_DSN');

        return $dsn === false || $dsn === '' ? null : new PDO($dsn);
    }

    protected static function prepare(PDO $pdo): void
    {
        $pdo->exec('CREATE EXTENSION IF NOT EXISTS postgis; DROP SCHEMA IF EXISTS preparer_typed CASCADE;
            CREATE SCHEMA preparer_typed; SET search_path TO preparer_typed, public');
    }
}
