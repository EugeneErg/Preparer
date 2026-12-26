<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Sql;
use PHPUnit\Framework\Attributes\TestDox;

/** Skipped unless PREPARER_MYSQL_DSN is set. */
final class MySqlTriggersTest extends TriggersResultsTestCase
{
    protected static function dsn(): string
    {
        return 'PREPARER_MYSQL_DSN';
    }

    #[TestDox('FOR EACH STATEMENT: MySQL has none')]
    public function testStatement(): void
    {
        $this->assertFails(fn () => $this->db()->execute(Sql::statement('CREATE OR REPLACE TRIGGER t AFTER INSERT ON t_orders FOR EACH STATEMENT DELETE FROM t_log')), PlacementException::class, 'triggers of a row only');
    }
}
