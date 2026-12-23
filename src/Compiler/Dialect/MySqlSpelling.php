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
    /** Bytes written into the text of a query. */
    public static function hex(string $bytes): string
    {
        return "X'" . bin2hex($bytes) . "'";
    }

    public function literal(int|float|string|bool|null $value): string
    {
        // bytes, which are no text in any quotes
        if (is_string($value) && (str_contains($value, "\0") || !mb_check_encoding($value, 'UTF-8'))) {
            return self::hex($value);
        }

        return Literals::write($value, static fn (string $s): string => "'" . str_replace(['\\', "'"], ['\\\\', "''"], $s) . "'");
    }
}
