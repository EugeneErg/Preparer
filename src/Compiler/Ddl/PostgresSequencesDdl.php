<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Ddl\CreateSequence;
use EugeneErg\Preparer\Ddl\DropSequence;
use EugeneErg\Preparer\Ddl\RestartSequence;

/** @internal */
final class PostgresSequencesDdl extends SequencesDdl
{
    public function create(CreateSequence $statement): array
    {
        $sequence = $statement->sequence;
        // unless told, one that goes up holds nothing below 1, and one that goes down nothing above -1
        $bound = match (true) {
            $sequence->step > 0 && $sequence->start < 1 => ' MINVALUE ' . PHP_INT_MIN,
            $sequence->step < 0 && $sequence->start > -1 => ' MAXVALUE ' . PHP_INT_MAX,
            default => '',
        };

        return ['CREATE SEQUENCE ' . ($statement->ifNotExists ? 'IF NOT EXISTS ' : '') . $this->text->qualified($sequence->schema, $sequence->name)
            . ' START WITH ' . $sequence->start . ' INCREMENT BY ' . $sequence->step . $bound];
    }

    public function restart(RestartSequence $statement): string
    {
        return 'ALTER SEQUENCE ' . $this->text->qualified($statement->sequence->schema, $statement->sequence->name) . ' RESTART' . ($statement->with === null ? '' : ' WITH ' . $statement->with);
    }

    public function drop(DropSequence $statement): array
    {
        return ['DROP SEQUENCE ' . ($statement->ifExists ? 'IF EXISTS ' : '') . $this->text->qualified($statement->sequence->schema, $statement->sequence->name) . ($statement->cascade ? ' CASCADE' : '')];
    }
}
