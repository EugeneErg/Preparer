<?php

declare(strict_types=1);

namespace Tests\Integration;

/** Skipped unless PREPARER_PG_DSN is set. */
final class PostgresPartitionsTest extends PartitionsResultsTestCase
{
    protected static function dsn(): string
    {
        return 'PREPARER_PG_DSN';
    }
}
