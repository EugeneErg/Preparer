<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Ddl\CreateSequence;
use EugeneErg\Preparer\Ddl\DropSequence;
use EugeneErg\Preparer\Ddl\RestartSequence;

/**
 * Sequences (docs/sequences.md).
 *
 * @internal
 */
abstract class SequencesDdl
{
    public function __construct(protected readonly DdlText $text)
    {
    }

    /** @return non-empty-list<string> */
    abstract public function create(CreateSequence $statement): array;

    abstract public function restart(RestartSequence $statement): string;

    /** @return non-empty-list<string> */
    abstract public function drop(DropSequence $statement): array;
}
