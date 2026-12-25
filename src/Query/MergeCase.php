<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

/** Which rows a WHEN of MERGE is of (docs/merge.md). */
enum MergeCase: string
{
    /** A row of the table and its pair in the source. */
    case Matched = 'MATCHED';
    /** A row of the source that the table has no pair for. */
    case NotMatched = 'NOT MATCHED';
    /** A row of the table that the source has no pair for. */
    case NotMatchedBySource = 'NOT MATCHED BY SOURCE';
}
