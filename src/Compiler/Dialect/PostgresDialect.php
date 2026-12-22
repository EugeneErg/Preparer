<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Compiler\Ddl\DdlWriter;
use EugeneErg\Preparer\Compiler\Ddl\PostgresDdl;
use EugeneErg\Preparer\Compiler\Writing\PostgresWriter;
use EugeneErg\Preparer\Compiler\Writing\QueryWriter;

final class PostgresDialect implements Dialect
{
    use PostgresReading;

    /**
     * @param bool $questionMarks "?" instead of $1, $2…: PDO takes only "?" and numbers them itself
     * @param string $version the server's, for what came later (WITH INHERIT FALSE from 16)
     */
    public function __construct(private readonly bool $questionMarks = false, private readonly string $version = '16.0')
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

    public function literal(int|float|string|bool|null $value): string
    {
        return Literals::write($value, static fn (string $s): string => "'" . str_replace("'", "''", $s) . "'");
    }

    public function writer(bool $inline = false): QueryWriter
    {
        return new PostgresWriter($this, $inline, $this->questionMarks);
    }

    public function ddl(): DdlWriter
    {
        return new PostgresDdl($this);
    }
}
