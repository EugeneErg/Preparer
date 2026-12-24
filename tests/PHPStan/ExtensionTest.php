<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Runs PHPStan with the extension on tests/PHPStan/data and compares the lines with errors with the lines
 * marked "// error". Skipped unless PHPStan is found (vendor/bin/phpstan, or PREPARER_PHPSTAN=/path/to/phpstan).
 */
final class ExtensionTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function files(): array
    {
        return [
            'only Preparer objects may be interpolated into Sql::*()' => ['interpolation.php'],
            'strings of SQL are read: words, functions, names, values' => ['sql.php'],
            'columns of a table with a schema are typed, unknown ones reported' => ['columns.php'],
            'a parameter is typed by the type it is declared with' => ['params.php'],
            'a JSON value is read as a number, a string or a boolean, not compared as one' => ['json.php'],
            'intervals go with their own family' => ['intervals.php'],
            'arrays keep the type of their elements' => ['arrays.php'],
            'a range ends in its own type' => ['ranges.php'],
            'an address is compared with addresses' => ['inet.php'],
            'a set takes its values as text or a list' => ['set.php'],
            'a column of a table that is not described has the type said' => ['typed.php'],
            'a function returns what it is described with, its body has its arguments' => ['functions.php'],
        ];
    }

    #[TestDox('PHPStan extension: $_dataName')]
    #[DataProvider('files')]
    public function testRule(string $file): void
    {
        $root = dirname(__DIR__, 2);
        $phpstan = getenv('PREPARER_PHPSTAN') ?: $root . '/vendor/bin/phpstan';

        if (!is_file($phpstan)) {
            self::markTestSkipped('PHPStan not found.');
        }

        $config = tempnam(sys_get_temp_dir(), 'preparer') . '.neon';
        file_put_contents($config, sprintf(
            "includes:\n    - %s/extension.neon\nparameters:\n    level: 8\n    paths:\n        - %s/tests/PHPStan/data\n",
            $root,
            $root,
        ));
        exec(sprintf(
            '%s %s analyse -c %s --no-progress --error-format=raw --autoload-file=%s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($phpstan),
            escapeshellarg($config),
            escapeshellarg($root . '/vendor/autoload.php'),
        ), $output);
        unlink($config);

        $reported = [];

        foreach ($output as $line) {
            if (preg_match('/' . preg_quote($file, '/') . ':(\d+):/', $line, $m) === 1) {
                $reported[(int) $m[1]] = (int) $m[1];
            }
        }

        ksort($reported);
        $reported = array_values($reported);
        $expected = [];

        foreach ((array) file($root . '/tests/PHPStan/data/' . $file) as $i => $line) {
            if (str_contains((string) $line, '// error')) {
                $expected[] = $i + 1;
            }
        }

        self::assertSame($expected, $reported, implode("\n", $output));
    }
}
