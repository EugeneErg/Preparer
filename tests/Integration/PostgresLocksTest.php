<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Enum\TableLock;
use EugeneErg\Preparer\Query\LockTable;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;

/** Skipped unless PREPARER_PG_DSN is set. */
final class PostgresLocksTest extends LocksResultsTestCase
{
    protected static function dsn(): string
    {
        return 'PREPARER_PG_DSN';
    }

    protected function impatient(PDO $db): void
    {
        $db->exec("SET lock_timeout = '300ms'");
    }

    #[TestDox('The other modes are PostgreSQL\'s')]
    public function testModes(): void
    {
        foreach (TableLock::cases() as $mode) {
            self::assertSame("LOCK TABLE \"a\", \"s\".\"b\" IN {$mode->value} MODE", (new PostgresCompiler())->compile(new LockTable([new Table('a'), new Table('b', 's')], $mode))->sql);
            self::assertSame("LOCK TABLE \"a\" IN {$mode->value} MODE NOWAIT", (new PostgresCompiler())->compile(Sql::statement("LOCK a IN {$mode->value} MODE NOWAIT"))->sql); // @phpstan-ignore preparer.rawInterpolation (words of the statement)
        }
    }
}
