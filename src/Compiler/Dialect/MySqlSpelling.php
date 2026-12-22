<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

/** @internal */
final readonly class MySqlSpelling implements Spelling
{
    public function __construct(private string $version)
    {
    }

    public function family(): string
    {
        return 'mysql';
    }

    public function atLeast(string $version): bool
    {
        return version_compare($this->version, $version, '>=');
    }

    public function quote(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    /** Backslashes are escaped too: MySQL reads them as escapes unless NO_BACKSLASH_ESCAPES. */
    public function literal(int|float|string|bool|null $value): string
    {
        return Literals::write($value, static fn (string $s): string => "'" . str_replace(['\\', "'"], ['\\\\', "''"], $s) . "'");
    }
}
