<?php

declare(strict_types=1);

namespace Tests\Placement;

use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Query\SelectQuery;
use PHPUnit\Framework\TestCase;

/**
 * Format of the expected SQL (docs/placement.md, §5.0):
 * sources are "t1", "t2"… in depth-first order of from(); lifted values are "c1", "c2"… per subquery,
 * in the order they are first needed (select, from/on, where, group by, having, order by);
 * identifiers are always quoted; user values are $1, $2… parameters. Whitespace is not significant.
 */
abstract class PlacementTestCase extends TestCase
{
    /** @param list<int|float|string|bool|null> $expectedParams */
    protected function assertCompiles(string $expectedSql, array $expectedParams, SelectQuery $query): void
    {
        $compiled = (new PostgresCompiler())->compile($query);

        self::assertSame(self::normalize($expectedSql), self::normalize($compiled->sql));
        self::assertSame($expectedParams, $compiled->params);
    }

    protected function assertRefuses(PlacementError $expected, SelectQuery $query): void
    {
        try {
            (new PostgresCompiler())->compile($query);
        } catch (PlacementException $e) {
            self::assertSame($expected, $e->error, $e->getMessage());

            return;
        }

        self::fail(sprintf('Expected %s (%s), the query compiled.', $expected->name, $expected->value));
    }

    private static function normalize(string $sql): string
    {
        $sql = (string) preg_replace('/\s+/', ' ', trim($sql));

        return (string) preg_replace('/\s*([(),])\s*/', '$1', $sql);
    }
}
