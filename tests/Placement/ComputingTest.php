<?php

declare(strict_types=1);

namespace Tests\Placement;

use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Sql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** Where a costly value is computed (docs/placement.md, П9): inside only when no step around may lose a row. */
final class ComputingTest extends TestCase
{
    private const INSIDE = '/REGEXP_REPLACE\([^)]*\) AS "c\d+"/';

    #[DataProvider('moved')]
    #[TestDox('Computed once, inside: $_dataName')]
    public function testMoved(string $sql): void
    {
        $sql = (new PostgresCompiler())->compile(Sql::select($sql))->sql; // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
        self::assertMatchesRegularExpression(self::INSIDE, $sql);
        self::assertSame(1, substr_count($sql, 'REGEXP_REPLACE'));
    }

    #[DataProvider('left')]
    #[TestDox('Computed where it is written: $_dataName')]
    public function testLeft(string $sql): void
    {
        self::assertDoesNotMatchRegularExpression(self::INSIDE, (new PostgresCompiler())->compile(Sql::select($sql))->sql); // @phpstan-ignore preparer.sqlNotLiteral (the test passes strings through)
    }

    /** @return iterable<string, array{string}> */
    public static function moved(): iterable
    {
        yield 'read twice, of groups' => ["SELECT TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') r, LOWER(TRANSLATE_REGEX('[ab]' IN x.name WITH 'z')) l FROM (FROM users GROUP BY name) x"];
        yield 'read once, multiplied by LEFT JOIN' => ["SELECT TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') r, o.id FROM (FROM users LIMIT 2) x LEFT JOIN orders o ON o.user_id = x.id"];
        yield 'of the first rows of no order' => ["SELECT x.id, TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') r, TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') || '!' l FROM (FROM users LIMIT 2) x"];
        yield 'in ORDER BY' => ["SELECT TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') r FROM (FROM users GROUP BY name) x ORDER BY TRANSLATE_REGEX('[ab]' IN x.name WITH 'z'), x.name"];
        yield 'grouped by' => ["SELECT TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') r, COUNT(*) n FROM (FROM users GROUP BY name) x GROUP BY TRANSLATE_REGEX('[ab]' IN x.name WITH 'z')"];
        yield 'in aggregates' => ["SELECT MAX(TRANSLATE_REGEX('[ab]' IN x.name WITH 'z')) a, MIN(TRANSLATE_REGEX('[ab]' IN x.name WITH 'z')) b FROM (FROM users GROUP BY name) x"];
        yield 'beside CORRELATE' => ["SELECT TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') r, TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') || 'x' q, o.count() n FROM (FROM users LIMIT 2) x CORRELATE orders o ON o.user_id = x.id"];
    }

    /** @return iterable<string, array{string}> */
    public static function left(): iterable
    {
        yield 'read once' => ["SELECT TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') r FROM (FROM users GROUP BY name) x"];
        yield 'of a subquery the databases merge' => ["SELECT TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') r, TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') || 'x' l FROM (FROM users) x"];
        yield 'WHERE outside' => ["SELECT TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') r, TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') || 'x' l FROM (FROM users GROUP BY name) x WHERE x.name <> 'c'"];
        yield 'LIMIT outside' => ["SELECT TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') r, TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') || 'x' l FROM (FROM users GROUP BY name) x LIMIT 1"];
        yield 'JOIN outside' => ["SELECT TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') r, TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') || 'x' l FROM (FROM users GROUP BY name) x JOIN orders o ON o.id = 1"];
        yield 'HAVING outside' => ["SELECT TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') r, COUNT(*) n FROM (FROM users GROUP BY name) x GROUP BY TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') HAVING COUNT(*) > 1"];
        yield 'the first rows by an order' => ["SELECT TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') r, TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') || 'x' l FROM (FROM users ORDER BY id LIMIT 2) x"];
        yield 'in CASE only' => ["SELECT CASE WHEN x.id = 1 THEN TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') END r, CASE WHEN x.id = 1 THEN TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') END l FROM (FROM users LIMIT 2) x"];
        yield 'groups outside by the column itself' => ["SELECT TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') r, TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') || 'x' l, COUNT(*) n FROM (FROM users GROUP BY name) x GROUP BY x.name"];
        yield 'the right side of LEFT JOIN' => ["SELECT TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') r, TRANSLATE_REGEX('[ab]' IN x.name WITH 'z') || 'x' l FROM orders o LEFT JOIN (FROM users LIMIT 2) x ON x.id = o.user_id"];
        yield 'cheap' => ["SELECT LOWER(x.name) r, LOWER(x.name) || 'x' l FROM (FROM users GROUP BY name) x"];
    }
}
