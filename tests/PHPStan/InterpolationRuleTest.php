<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Runs PHPStan with the extension on tests/PHPStan/data and compares the errors with the lines marked
 * "// error". Skipped unless PHPStan is found (vendor/bin/phpstan, or PREPARER_PHPSTAN=/path/to/phpstan).
 */
final class InterpolationRuleTest extends TestCase
{
    #[TestDox('Only Preparer objects may be interpolated into Sql::*()')]
    public function testRule(): void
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
            if (preg_match('/interpolation\.php:(\d+):/', $line, $m) === 1) {
                $reported[] = (int) $m[1];
            }
        }

        $expected = [];

        foreach ((array) file($root . '/tests/PHPStan/data/interpolation.php') as $i => $line) {
            if (str_contains((string) $line, '// error')) {
                $expected[] = $i + 1;
            }
        }

        self::assertSame($expected, $reported, implode("\n", $output));
    }
}
