<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use EugeneErg\Preparer\Access\AccessStatement;
use EugeneErg\Preparer\Compiler\Placement\Unwind;
use EugeneErg\Preparer\Ddl\DdlStatement;
use EugeneErg\Preparer\Query\Statement;

/**
 * Two steps (docs/placement.md, §5a): Unwind makes an ordinary query of the user's, the same for every database; the
 * database writes it. Tables and rights have nothing to unwind.
 *
 * @internal
 */
final class Compilation
{
    public static function compile(Statement $statement, Database $database): CompiledQuery
    {
        return $database->write($statement instanceof DdlStatement || $statement instanceof AccessStatement
            ? $statement
            : (new Unwind())->statement($statement));
    }
}
