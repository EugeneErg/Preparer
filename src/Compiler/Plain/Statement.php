<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Query\Shape;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\ArrayOf;
use EugeneErg\Preparer\Expression\RangeOf;
use EugeneErg\Preparer\Schema\ColumnType;

/**
 * What the first step gives and the second writes: a statement where nothing of ours is left. Its values are not
 * Expressions of the user any more, so one that was not unwound cannot get here (docs/placement.md). A value alone is an
 * expression of a CHECK, a DEFAULT, an index.
 *
 * @internal
 */
final readonly class Statement
{
    /**
     * @param list<With> $with each after the ones it reads
     * @param int $aliases how many t1, t2… are taken
     * @param array<string, SqlType|ArrayOf|RangeOf|ColumnType|\EugeneErg\Preparer\Value\RowsText> $columns what it returns
     */
    public function __construct(
        public Select|Insert|Modify|Several|Merge|SetVariable|Notify|Call|Inputs|Value $body,
        public array $with,
        public bool $recursive,
        public int $aliases,
        public array $columns,
        /** How its rows look: with arrays inside. */
        public ?Shape $shape = null,
    ) {
    }
}
