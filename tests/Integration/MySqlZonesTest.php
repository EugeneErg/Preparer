<?php

declare(strict_types=1);

namespace Tests\Integration;

use DateTimeImmutable;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Sql;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\Connection;

/** Skipped unless PREPARER_MYSQL_DSN is set. */
final class MySqlZonesTest extends ZonesResultsTestCase
{
    protected static function connect(): ?PDO
    {
        $dsn = getenv('PREPARER_MYSQL_DSN');

        return $dsn === false || $dsn === '' ? null : new PDO($dsn);
    }

    protected static function session(string $zone): string
    {
        return "SET time_zone = '$zone'";
    }

    #[TestDox('Years of which MySQL has no zones are refused: it would leave such a time as it is')]
    public function testYears(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('from 1970 to 2037 only');
        (new Connection(self::connect() ?? throw new \LogicException('No connection.')))->fetchAll((new SelectQuery())->select(['a' => Sql::value(new DateTimeImmutable('2050-07-01'))->atTimeZone('Europe/Berlin')]));
    }
}
