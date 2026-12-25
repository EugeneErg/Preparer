<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

/** What becomes of a temporary table when the transaction ends (docs/ddl.md): PostgreSQL's. Unless told, it stays as it is. */
enum OnCommit: string
{
    /** The table goes with the transaction it was made in. */
    case Drop = 'DROP';

    /** The table stays, its rows go: after each transaction. */
    case DeleteRows = 'DELETE ROWS';
}
