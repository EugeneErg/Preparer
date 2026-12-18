<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

/** How a source is attached to a query. See docs/placement.md, Р7 and Р9. */
enum JoinType: string
{
    /** Like SQL FROM: `FROM a, b` without a condition, `FROM a, b WHERE cond` with one. */
    case Inner = 'inner';
    case Left = 'left';
    case Right = 'right';
    case Full = 'full';
    /** Computed for each row of the parent and never multiplies it. */
    case Correlate = 'correlate';
}
