<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use EugeneErg\Preparer\Access\AccessStatement;
use EugeneErg\Preparer\Compiler\Access\MySqlAccess;
use EugeneErg\Preparer\Compiler\Ddl\MySqlDdl;
use EugeneErg\Preparer\Compiler\Dialect\MySqlSpelling;
use EugeneErg\Preparer\Compiler\Writing\MySqlWriter;
use EugeneErg\Preparer\Ddl\DdlStatement;

/**
 * MySQL 8.0.
 *
 * @internal
 */
final readonly class MySqlDatabase implements Database
{
    /**
     * @param array{int, int} $searchWords the shortest and the longest word the server's full-text indexes keep
     *        (innodb_ft_min_token_size, innodb_ft_max_token_size; docs/search.md)
     * @param bool $inTransaction the query runs in an open transaction: a FULLTEXT index sees only committed rows
     */
    public function __construct(private string $version, private array $searchWords, private bool $inTransaction)
    {
    }

    public function write(Plain\Statement|DdlStatement|AccessStatement $statement): CompiledQuery
    {
        $spelling = new MySqlSpelling($this->version);
        // a writer of one query keeps its parameters: a new one each time
        $queries = fn (bool $inline): MySqlWriter => new MySqlWriter($spelling, $inline, $this->searchWords, $this->inTransaction);

        return match (true) {
            $statement instanceof Plain\Statement => $queries(false)->write($statement),
            $statement instanceof DdlStatement => (new MySqlDdl($spelling, static fn (): MySqlWriter => $queries(true)))->write($statement),
            $statement instanceof AccessStatement => (new MySqlAccess($spelling))->write($statement),
        };
    }
}
