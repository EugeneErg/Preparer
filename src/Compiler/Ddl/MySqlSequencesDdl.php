<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Compiler\Dialect\MySqlSequences;
use EugeneErg\Preparer\Ddl\CreateSequence;
use EugeneErg\Preparer\Ddl\DropSequence;
use EugeneErg\Preparer\Ddl\RestartSequence;

/** @internal */
final class MySqlSequencesDdl extends SequencesDdl
{
    public function create(CreateSequence $statement): array
    {
        $spelling = $this->text->spelling;
        $table = MySqlSequences::table($spelling, $statement->sequence);
        $function = MySqlSequences::function($spelling, $statement->sequence);
        $mark = $spelling->literal(MySqlSequences::MARK);
        $body = MySqlSequences::body($table, $mark);
        // the function first: without the right to make one nothing is left behind
        $functions = match (true) {
            !$statement->ifNotExists => ["CREATE FUNCTION $function$body"],
            $spelling->atLeast('8.0.29') => ["CREATE FUNCTION IF NOT EXISTS $function$body"],
            default => ["DROP FUNCTION IF EXISTS $function", "CREATE FUNCTION $function$body"], // the same one
        };

        return [...$functions, 'CREATE TABLE ' . ($statement->ifNotExists ? 'IF NOT EXISTS ' : '') . $table . ' (' . MySqlSequences::columns($statement->sequence) . ") COMMENT = $mark"];
    }

    /** The table is empty, so its count goes back. */
    public function restart(RestartSequence $statement): string
    {
        return 'ALTER TABLE ' . MySqlSequences::table($this->text->spelling, $statement->sequence)
            . ' ALTER COLUMN `restart` SET DEFAULT ' . ($statement->with ?? 'NULL') . ', AUTO_INCREMENT = 1';
    }

    public function drop(DropSequence $statement): array
    {
        if ($statement->cascade) {
            $this->text->need(DdlFeature::Cascade);
        }

        $ifExists = $statement->ifExists ? 'IF EXISTS ' : '';

        return [
            'DROP TABLE ' . $ifExists . MySqlSequences::table($this->text->spelling, $statement->sequence),
            'DROP FUNCTION ' . $ifExists . MySqlSequences::function($this->text->spelling, $statement->sequence),
        ];
    }
}
