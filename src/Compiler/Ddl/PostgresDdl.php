<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Compiler\Dialect\Spelling;
use EugeneErg\Preparer\Compiler\Writing\Writer;

/**
 * DDL of PostgreSQL: who writes what, and what it lacks.
 *
 * @internal
 */
final class PostgresDdl
{
    /** @param \Closure(): Writer $queries */
    public static function of(Spelling $spelling, \Closure $queries): StandardDdl
    {
        $text = new DdlText($spelling, $queries, lacks: [
            DdlFeature::ReplaceMaterializedView, DdlFeature::RenameWithOtherChanges, DdlFeature::IndexesOfTable, DdlFeature::CommentsInside,
            ...($spelling->atLeast('15') ? [] : [DdlFeature::NullsEqual]),
        ]);
        $columns = new PostgresColumnsDdl($text);
        $constraints = new PostgresConstraintsDdl($text, $columns);
        $indexes = new PostgresIndexesDdl($text, $columns);
        $partitions = new PostgresPartitionsDdl($text);

        return new StandardDdl(
            $text,
            new PostgresTablesDdl($text, $columns, $constraints, $indexes, $partitions),
            new AlterDdl($text, $columns, $constraints, $indexes, $partitions),
            $indexes,
            new PostgresFunctionsDdl($text, $columns),
            new PostgresProceduresDdl($text, $columns),
            new PostgresTriggersDdl($text, $columns),
            new PostgresSequencesDdl($text),
            $constraints,
        );
    }
}
