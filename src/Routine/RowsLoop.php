<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Routine;

use EugeneErg\Preparer\Expression\Argument;
use EugeneErg\Preparer\Query\SelectQuery;

/** @internal FOR … AS (SELECT …) DO … END FOR: the columns of each row are in $row */
final readonly class RowsLoop implements Step
{
    /**
     * @param non-empty-list<Argument> $row
     * @param list<Step> $steps
     */
    public function __construct(public string $label, public SelectQuery $query, public array $row, public array $steps)
    {
    }
}
