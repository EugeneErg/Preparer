<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Ddl\CreateProcedure;
use EugeneErg\Preparer\Ddl\DropProcedure;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\DbProcedure;
use EugeneErg\Preparer\Sql;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;

/** Skipped unless PREPARER_PG_DSN is set. */
final class PostgresProceduresTest extends ProceduresResultsTestCase
{
    protected static function connect(): ?PDO
    {
        $dsn = getenv('PREPARER_PG_DSN');

        return $dsn === false || $dsn === '' ? null : new PDO($dsn);
    }

    #[TestDox('A query as a value is refused, as the database refuses it; two procedures of one name are told apart')]
    public function testOfPostgres(): void
    {
        $body = static fn ($a, $b) => $b->set($a->b, $a->a);
        $number = new DbProcedure('given', ['a' => Column::integer()], ['b' => Column::integer()], $body);
        $text = new DbProcedure('given', ['a' => Column::text()], ['b' => Column::text()], $body);
        $db = $this->db();
        $db->execute(new CreateProcedure($number));
        $db->execute(new CreateProcedure($text));
        self::assertSame([['b' => 5], ['b' => 'x']], [$db->fetchOne($number(5)), $db->fetchOne($text('x'))]);
        self::assertSame('CALL "given"(CAST(? AS integer), NULL)', $db->compile($number(5))->sql);
        $db->execute(new DropProcedure($text));
        self::assertSame(['b' => 5], $db->fetchOne($number(5)));
        $this->expectException(PlacementException::class);
        $this->expectExceptionMessage('read it first');
        $db->fetchOne($number(Sql::select("SELECT MAX(a.id) AS m FROM {$this->accounts()} a")->value()));
    }
}
