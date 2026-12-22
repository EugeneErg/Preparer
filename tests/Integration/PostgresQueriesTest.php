<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Compiler\Compiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use PDO;

/** Skipped unless PREPARER_PG_DSN is set. */
final class PostgresQueriesTest extends QueriesResultsTestCase
{
    protected static function connect(): ?PDO
    {
        $dsn = getenv('PREPARER_PG_DSN');

        return $dsn === false || $dsn === '' ? null : new PDO($dsn);
    }

    protected static function prepare(PDO $pdo): void
    {
        $pdo->exec('DROP SCHEMA IF EXISTS preparer_queries CASCADE; CREATE SCHEMA preparer_queries; SET search_path TO preparer_queries');
    }

    protected function older(): Compiler
    {
        return new PostgresCompiler(questionMarks: true, version: '12.0'); // WITH TIES written with RANK()
    }
}
