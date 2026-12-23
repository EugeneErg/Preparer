<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

/** @internal */
final readonly class PostgresSpelling implements Spelling
{
    /** @param string $version the server's, for what came later (WITH INHERIT FALSE from 16) */
    public function __construct(private string $version)
    {
    }

    public function family(): string
    {
        return 'postgres';
    }

    public function atLeast(string $version): bool
    {
        return version_compare($this->version, $version, '>=');
    }

    public function quote(string $identifier): string
    {
        return self::identifier($identifier);
    }

    public static function identifier(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    /** Bytes as a text PostgreSQL reads them from: a driver passes it as any other. */
    public static function hex(string $bytes): string
    {
        return '\\x' . bin2hex($bytes);
    }

    public function literal(int|float|string|bool|null $value): string
    {
        return Literals::write($value, static fn (string $s): string => "'" . str_replace("'", "''", $s) . "'");
    }
}
