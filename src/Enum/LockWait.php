<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

/** What a locking read does with rows someone else has locked. */
enum LockWait: string
{
    case Wait = '';
    /** Fail at once. */
    case NoWait = 'NOWAIT';
    /** Leave them out of the result (job queues). */
    case SkipLocked = 'SKIP LOCKED';
}
