<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Compiler\Dialect\Spelling;
use EugeneErg\Preparer\Compiler\Writing\Writer;

/**
 * DDL of MySQL 8.0: who writes what, and what it lacks.
 *
 * @internal
 */
final class MySqlDdl
{
    /** @param \Closure(): Writer $queries */
    public static function of(Spelling $spelling, \Closure $queries): StandardDdl
    {
        $text = new DdlText($spelling, $queries, lacks: [
            DdlFeature::MaterializedViews, DdlFeature::Cascade, DdlFeature::IndexIfExists, DdlFeature::PartialIndexes, DdlFeature::IndexNullsOrder, DdlFeature::NullsEqual,
            DdlFeature::ReplaceMaterializedView, DdlFeature::SetDefaultAction, DdlFeature::Collations, DdlFeature::DropSchemaRestrict, DdlFeature::OnCommit, DdlFeature::Deferrable, DdlFeature::TemporaryWithoutOverlaps,
            DdlFeature::RowSecurity, DdlFeature::TemporaryPartitions, DdlFeature::ForeignKeysOfPartitions, DdlFeature::DefaultPartition,
            ...($spelling->atLeast('8.0.16') ? [] : [DdlFeature::CheckConstraints]),
            ...($spelling->atLeast('8.0.19') ? [] : [DdlFeature::DropConstraintByName]),
        ]);
        $columns = new MySqlColumnsDdl($text);
        $constraints = new MySqlConstraintsDdl($text, $columns);
        $indexes = new MySqlIndexesDdl($text, $columns);
        $partitions = new MySqlPartitionsDdl($text);

        return new StandardDdl(
            $text,
            new MySqlTablesDdl($text, $columns, $constraints, $indexes, $partitions),
            new MySqlAlterDdl($text, $columns, $constraints, $indexes, $partitions),
            $indexes,
            new MySqlFunctionsDdl($text, $columns),
            new MySqlProceduresDdl($text, $columns),
            new MySqlTriggersDdl($text, $columns),
            new MySqlSequencesDdl($text),
            $constraints,
        );
    }
}
