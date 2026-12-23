<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Ddl\CreateProcedure;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\DbProcedure;
use EugeneErg\Preparer\Sql;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;

/** Skipped unless PREPARER_MYSQL_DSN is set. */
final class MySqlProceduresTest extends ProceduresResultsTestCase
{
    protected static function connect(): ?PDO
    {
        $dsn = getenv('PREPARER_MYSQL_DSN');

        return $dsn === false || $dsn === '' ? null : new PDO($dsn);
    }

    #[TestDox('What it gives back is read by another query: one text has not both; without it, CALL is all')]
    public function testCompiled(): void
    {
        $in = ['n' => Column::integer()];
        self::assertSame('CALL `p`(?)', $this->db()->compile((new DbProcedure('p', $in))(1))->sql);
        $this->expectException(PlacementException::class);
        $this->expectExceptionMessage('read by another query');
        (new MySqlCompiler())->compile((new DbProcedure('p', $in, $in))(1));
    }

    #[TestDox('A query as a value')]
    public function testQueryGiven(): void
    {
        $p = new DbProcedure('given', ['a' => Column::integer()], ['b' => Column::integer()], static fn ($a, $b) => $b->set($a->b, $a->a));
        $this->db()->execute(new CreateProcedure($p));
        self::assertSame(['b' => 6], $this->db()->fetchOne($p(Sql::select("SELECT MAX(a.id) AS m FROM {$this->accounts()} a")->value())));
    }
}
