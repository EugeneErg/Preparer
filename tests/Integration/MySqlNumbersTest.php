<?php

declare(strict_types=1);

namespace Tests\Integration;

/** Skipped unless PREPARER_MYSQL_DSN is set. */
final class MySqlNumbersTest extends NumbersResultsTestCase
{
    protected static function dsn(): string
    {
        return 'PREPARER_MYSQL_DSN';
    }
}
