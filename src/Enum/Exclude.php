<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

/** EXCLUDE of a window's frame: rows left out of it (docs/queries.md, §3). */
enum Exclude: string
{
    /** The row itself. */
    case CurrentRow = 'CURRENT ROW';
    /** The row and its equals by the order. */
    case Group = 'GROUP';
    /** Its equals, but not the row itself. */
    case Ties = 'TIES';
}
