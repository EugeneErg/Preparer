<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use EugeneErg\Preparer\Access\AccessStatement;
use EugeneErg\Preparer\Compiler\Access\AccessRenderer;
use EugeneErg\Preparer\Compiler\Ddl\DdlRenderer;
use EugeneErg\Preparer\Compiler\Dialect\Dialect;
use EugeneErg\Preparer\Compiler\Placement\Unwind;
use EugeneErg\Preparer\Ddl\DdlStatement;
use EugeneErg\Preparer\Query\Statement;

/**
 * A query goes in two steps (docs/placement.md): Unwind makes an ordinary one of it, the same for every database, and
 * the writer of the database makes its text.
 *
 * @internal
 */
final class Compilation
{
    public static function compile(Statement $statement, Dialect $dialect): CompiledQuery
    {
        if ($statement instanceof AccessStatement) {
            [$statements, $secrets] = (new AccessRenderer($dialect))->render($statement);

            return new CompiledQuery(
                implode(";\n", $statements),
                [],
                [],
                count($statements) > 1 ? $statements : [],
                [],
                $secrets,
                $dialect->literal(...),
            );
        }

        if ($statement instanceof DdlStatement) {
            $statements = (new DdlRenderer($dialect))->render($statement);

            return new CompiledQuery(implode(";\n", $statements), [], [], count($statements) > 1 ? $statements : []);
        }

        return $dialect->writer()->write((new Unwind())->statement($statement));
    }
}
