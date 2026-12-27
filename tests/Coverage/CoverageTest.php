<?php

declare(strict_types=1);

namespace Tests\Coverage;

use EugeneErg\Preparer\Compiler\Compiler;
use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Sql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * What of SQL is taken, and what becomes of it: queries.txt has each query with its text for both databases, or why it is
 * refused. No database is asked. After a change that is meant, or to add a query (its line alone is enough):
 *
 *     COVERAGE_WRITE=1 vendor/bin/phpunit tests/Coverage
 *
 * and read the difference: each line of it is what the change does to those who use the library.
 */
final class CoverageTest extends TestCase
{
    private const FILE = __DIR__ . '/queries.txt';

    #[DataProvider('queries')]
    #[TestDox('$sql')]
    public function testQuery(string $sql, string $expected): void
    {
        self::assertSame($expected, self::outcome($sql));
    }

    #[TestDox('No query is there twice')]
    public function testOnce(): void
    {
        $twice = array_keys(array_filter(array_count_values(array_column(self::blocks(), 0)), static fn (int $n): bool => $n > 1));
        self::assertSame([], $twice);
    }

    /** @return iterable<string, array{string, string}> */
    public static function queries(): iterable
    {
        $blocks = self::blocks();

        if ((string) getenv('COVERAGE_WRITE') !== '') {
            $blocks = array_map(static fn (array $b): array => [$b[0], self::isTitle($b[0]) ? '' : self::outcome($b[0])], $blocks);
            file_put_contents(self::FILE, implode("\n", array_map(static fn (array $b): string => $b[0] . "\n" . ($b[1] === '' ? '' : $b[1] . "\n"), $blocks)));
        }

        foreach ($blocks as $block) {
            if (!self::isTitle($block[0])) {
                yield $block[0] => $block;
            }
        }
    }

    /** @return list<array{string, string}> a query and what is under it */
    private static function blocks(): array
    {
        $blocks = [];

        foreach (explode("\n", (string) file_get_contents(self::FILE)) as $line) {
            $last = count($blocks) - 1;

            if ($line !== '' && !str_starts_with($line, '    ')) {
                $blocks[] = [$line, ''];
            } elseif ($line !== '' && $last >= 0) {
                $blocks[$last][1] .= ($blocks[$last][1] === '' ? '' : "\n") . $line;
            }
        }

        return $blocks;
    }

    private static function isTitle(string $line): bool
    {
        return str_starts_with($line, '# ');
    }

    private static function outcome(string $sql): string
    {
        try {
            $statement = Sql::statement($sql); // @phpstan-ignore preparer.sqlNotLiteral (the lines of the file)
        } catch (Throwable $e) {
            return self::line('not read', self::why($e));
        }

        $of = static function (Compiler $compiler) use ($statement): string {
            try {
                return $compiler->compile($statement)->sql;
            } catch (Throwable) {
                try {
                    // the first query of it, that Connection would send
                    $first = $compiler->plan($statement)->start()->current();
                } catch (Throwable $e) {
                    return 'refused: ' . self::why($e);
                }

                return preg_match('/information_schema|^SHOW CREATE/', $first->sql) === 1
                    ? 'by several queries, or by one after the table is read from the database'
                    : 'by several queries, the first: ' . $first->sql;
            }
        };

        return self::line('postgres', $of(new PostgresCompiler(version: '16.0'))) . "\n" . self::line('mysql', $of(new MySqlCompiler('8.0.46')));
    }

    private static function line(string $of, string $what): string
    {
        return '    ' . str_pad($of . ':', 10) . str_replace("\n", "\n              ", $what);
    }

    /** Without all that might stand there instead: that list grows with the grammar. */
    private static function why(Throwable $e): string
    {
        return trim((string) preg_replace(['/, expected .*? (?=At line)/s', '/\s+/'], ' ', $e->getMessage()));
    }
}
