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
    public function __construct(private readonly string $version = '8.0.19')
    {
    }

    public function compile(Statement $statement): CompiledQuery
    {
        return (new Compilation($this->dialect()))->compile($statement);
    }

    public function dialect(): MySqlDialect
    {
        return new MySqlDialect($this->version);
    }
}
