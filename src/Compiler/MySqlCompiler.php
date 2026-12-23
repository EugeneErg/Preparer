<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use EugeneErg\Preparer\Compiler\Dialect\MySqlReading;
use EugeneErg\Preparer\Compiler\Dialect\MySqlSpelling;
use EugeneErg\Preparer\Compiler\Dialect\SchemaReading;
use EugeneErg\Preparer\Query\Statement;

/**
 * MySQL 8.0. The version decides what is available: LATERAL from 8.0.14 (E7 below),
 * VALUES ROW(…) from 8.0.19 (UNION ALL below). FULL JOIN is made of LEFT JOIN and UNION ALL.
 */
final class MySqlCompiler implements Compiler
{
    /**
     * @param array{int, int} $searchWords the shortest and the longest word the server's full-text indexes keep
     *        (innodb_ft_min_token_size, innodb_ft_max_token_size; docs/search.md)
     * @param bool $inTransaction for a query run in an open transaction: a full-text search reads the text
     *        itself, since the FULLTEXT index sees only committed rows (docs/search.md)
     */
    public function __construct(
        private readonly string $version = '8.0.19',
        private readonly array $searchWords = [3, 84],
        private readonly bool $inTransaction = false,
    ) {
    }

    /** The same compiler for queries run in an open transaction (Connection takes it there itself). */
    public function inTransaction(bool $inTransaction = true): self
    {
        return new self($this->version, $this->searchWords, $inTransaction);
    }

    public function compile(Statement $statement): CompiledQuery
    {
        return Compilation::compile($statement, new MySqlDatabase($this->version, $this->searchWords, $this->inTransaction));
    }

    /**
     * @internal RETURNING as a few statements of an open transaction
     *
     * @param \Closure(CompiledQuery): \PDOStatement $run
     * @param \Closure(): int $lastId
     */
    public function returning(\Closure $run, \Closure $lastId): MySqlReturning
    {
        return new MySqlReturning(new MySqlDatabase($this->version, $this->searchWords, true), $run, $lastId);
    }

    /**
     * @internal MERGE as a few statements of an open transaction
     *
     * @param \Closure(CompiledQuery): \PDOStatement $run
     */
    public function merging(\Closure $run): MySqlMerge
    {
        return new MySqlMerge(new MySqlDatabase($this->version, $this->searchWords, true), $run);
    }

    public function schema(): SchemaReading
    {
        return new MySqlReading(new MySqlSpelling($this->version));
    }
}
