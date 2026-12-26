<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

/**
 * What others may do with a table that is locked, new LockTable($orders, TableLock::Share) (docs/locks.md).
 * The two first are of both databases, the rest PostgreSQL's.
 */
enum TableLock: string
{
    /** Read only. */
    case Exclusive = 'EXCLUSIVE';

    /** Read, and lock it the same way; no one writes, neither do its holders while there are several. */
    case Share = 'SHARE';

    /** Nothing, not even read: as DROP TABLE has it. */
    case AccessExclusive = 'ACCESS EXCLUSIVE';

    /** Read and lock its rows. */
    case ShareRowExclusive = 'SHARE ROW EXCLUSIVE';

    /** Read and write, not change the table itself. */
    case ShareUpdateExclusive = 'SHARE UPDATE EXCLUSIVE';

    /** The same as one who writes has. */
    case RowExclusive = 'ROW EXCLUSIVE';

    /** The same as one who locks rows has. */
    case RowShare = 'ROW SHARE';

    /** The same as one who reads has: the table is not dropped meanwhile. */
    case AccessShare = 'ACCESS SHARE';
}
