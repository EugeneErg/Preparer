<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Enum\TableLock;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Query\LockTable;
use EugeneErg\Preparer\Source\Table;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\Connection;

/** Skipped unless PREPARER_MYSQL_DSN is set. */
final class MySqlLocksTest extends LocksResultsTestCase
{
    protected static function dsn(): string
    {
        return 'PREPARER_MYSQL_DSN';
    }

    protected function impatient(PDO $db): void
    {
        $db->exec('SET innodb_lock_wait_timeout = 1');
    }

    #[TestDox('Below REPEATABLE READ new rows are not kept out: refused; so are the modes it has not')]
    public function testRefusedThere(): void
    {
        $pdo = new PDO((string) getenv(self::dsn()));
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $db = new Connection($pdo);
        $db->begin();

        foreach ([[new LockTable(new Table('l_rows')), 'READ COMMITTED'], [new LockTable(new Table('l_rows'), TableLock::AccessExclusive), 'ACCESS EXCLUSIVE']] as [$lock, $message]) {
            try {
                $db->execute($lock);
                self::fail('It has not failed.');
            } catch (PlacementException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }
}
