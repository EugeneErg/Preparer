<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;

/** Skipped unless PREPARER_PG_DSN is set. */
final class PostgresZonesTest extends ZonesResultsTestCase
{
    protected static function connect(): ?PDO
    {
        $dsn = getenv('PREPARER_PG_DSN');

        return $dsn === false || $dsn === '' ? null : new PDO($dsn);
    }

    protected static function session(string $zone): string
    {
        return $zone[0] === '-' ? "SET TIME ZONE INTERVAL '$zone' HOUR TO MINUTE" : "SET TIME ZONE '$zone'";
    }
}
