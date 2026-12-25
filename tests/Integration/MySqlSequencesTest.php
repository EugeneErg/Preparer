<?php

declare(strict_types=1);

namespace Tests\Integration;

/** Skipped unless PREPARER_MYSQL_DSN is set. */
final class MySqlSequencesTest extends SequencesResultsTestCase
{
    protected static function dsn(): string
    {
        return 'PREPARER_MYSQL_DSN';
    }
}
