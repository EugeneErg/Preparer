<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use EugeneErg\Preparer\Compiler\Dialect\MySqlDialect;
use EugeneErg\Preparer\Compiler\Placement\Compilation;
use EugeneErg\Preparer\Query\Statement;

/**
 * MySQL 8.0. The version decides what is available: LATERAL from 8.0.14 (E7 below),
 * VALUES ROW(…) from 8.0.19 (UNION ALL below). No FULL JOIN (E11).
 */
final class MySqlCompiler implements Compiler
{
    /**
     * @param array{int, int} $searchWords the shortest and the longest word the server's full-text indexes keep
     *        (innodb_ft_min_token_size, innodb_ft_max_token_size; docs/search.md)
     */
    public function __construct(private readonly string $version = '8.0.19', private readonly array $searchWords = [3, 84])
    {
    }

    public function compile(Statement $statement): CompiledQuery
    {
        return (new Compilation($this->dialect()))->compile($statement);
    }

    public function dialect(): MySqlDialect
    {
        return new MySqlDialect($this->version, $this->searchWords);
    }
}
