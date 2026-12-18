<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

/** What a locking read takes on the rows it returns (docs/queries.md, §5). */
enum LockMode: string
{
    /** FOR UPDATE: no one else may change, delete or lock them. */
    case Update = 'UPDATE';

    /** FOR SHARE: others may read and share-lock, not change. */
    case Share = 'SHARE';

    /** PostgreSQL: FOR NO KEY UPDATE — like Update, but lets foreign keys to the rows be checked. */
    case NoKeyUpdate = 'NO KEY UPDATE';

    /** PostgreSQL: FOR KEY SHARE — only keeps the key from changing. */
    case KeyShare = 'KEY SHARE';
}
