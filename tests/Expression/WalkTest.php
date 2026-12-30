<?php

declare(strict_types=1);

namespace Tests\Expression;

use EugeneErg\Preparer\Expression\Walk;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class WalkTest extends TestCase
{
    /** One table may stand in a query twice: described alike, they are two sources still. */
    public function testTwoTablesAlikeAreTwoSources(): void
    {
        $first = new Table('orders', columns: ['id' => Column::integer()]);
        $second = new Table('orders', columns: ['id' => Column::integer()]);
        $rows = (new Rows())->from($first)->from($second);

        self::assertSame([$rows, $first, $second], Walk::allSources($rows));
    }

    /** What a query is knows nothing of how it is written for a database. */
    public function testTheModelDoesNotKnowTheCompiler(): void
    {
        $root = dirname(__DIR__, 2) . '/src/';
        $found = [];

        foreach (['Ddl', 'Enum', 'Expression', 'Query', 'Routine', 'Source', 'Type', 'Value'] as $part) {
            /** @var SplFileInfo $file */
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . $part, FilesystemIterator::SKIP_DOTS)) as $file) {
                if (str_contains((string) file_get_contents($file->getPathname()), 'EugeneErg\\Preparer\\Compiler\\')) {
                    $found[] = $part . '/' . $file->getFilename();
                }
            }
        }

        self::assertSame([], $found);
    }
}
