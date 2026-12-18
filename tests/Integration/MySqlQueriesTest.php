<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Compiler\Compiler;
use EugeneErg\Preparer\Compiler\MySqlCompiler;
use PDO;

/** Skipped unless PREPARER_MYSQL_DSN is set. */
final class MySqlQueriesTest extends QueriesResultsTestCase
{
    protected static function connect(): ?PDO
    {
        $dsn = getenv('PREPARER_MYSQL_DSN');

        return $dsn === false || $dsn === '' ? null : new PDO($dsn);
    }

    protected static function prepare(PDO $pdo): void
    {
    }

    protected function older(): Compiler
    {
        return new MySqlCompiler('8.0.30'); // INTERSECT / EXCEPT written with [NOT] EXISTS
    }
}
