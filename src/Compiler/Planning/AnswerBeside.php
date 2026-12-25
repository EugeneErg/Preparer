<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Planning;

use EugeneErg\Preparer\Plan\Answer;

/**
 * An answer some of whose columns were read by another query: what the driver knows of them is there.
 *
 * @internal
 */
final readonly class AnswerBeside implements Answer
{
    public function __construct(private Answer $answer, private Answer $beside)
    {
    }

    public function rows(): array
    {
        return $this->answer->rows();
    }

    public function count(): int
    {
        return $this->answer->count();
    }

    public function lastId(): int
    {
        return $this->answer->lastId();
    }

    public function columns(): array
    {
        return $this->answer->columns() + $this->beside->columns();
    }
}
