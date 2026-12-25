<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

/** When a key is checked, of one that may wait (docs/ddl.md). */
enum Deferrable: string
{
    /** At COMMIT. */
    case Deferred = 'DEFERRABLE INITIALLY DEFERRED';

    /** After each statement, until SET CONSTRAINTS … DEFERRED says otherwise for the transaction. */
    case Immediate = 'DEFERRABLE INITIALLY IMMEDIATE';
}
