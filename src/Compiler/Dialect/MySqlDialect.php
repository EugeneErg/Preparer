<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Compiler\Ddl\DdlWriter;
use EugeneErg\Preparer\Compiler\Ddl\MySqlDdl;
use EugeneErg\Preparer\Compiler\Writing\MySqlWriter;
use EugeneErg\Preparer\Compiler\Writing\QueryWriter;

/** MySQL 8.0. LATERAL needs 8.0.14, VALUES ROW(…) 8.0.19; below that VALUES becomes UNION ALL. */
final class MySqlDialect implements Dialect
{
    use MySqlReading;

    /**
     * @param array{int, int} $searchWords the shortest and the longest word the server's full-text indexes keep
     *        (innodb_ft_min_token_size, innodb_ft_max_token_size; docs/search.md)
     * @param bool $inTransaction the query runs in an open transaction: a FULLTEXT index sees only committed
     *        rows, so a search there reads the text itself (REGEXP_LIKE), without the index
     */
    public function __construct(
        private readonly string $version = '8.0.19',
        private readonly array $searchWords = [3, 84],
        private readonly bool $inTransaction = false,
    ) {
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

    public function writer(bool $inline = false): QueryWriter
    {
        return new MySqlWriter($this, $inline, $this->searchWords, $this->inTransaction);
    }

    public function ddl(): DdlWriter
    {
        return new MySqlDdl($this);
    }
}
