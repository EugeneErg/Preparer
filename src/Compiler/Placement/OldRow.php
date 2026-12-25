<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

/**
 * What the row before the change is, where values of it are placed.
 *
 * @internal
 */
enum OldRow
{
    /** There was none: the row is inserted. */
    case None;
    /** The row read here: one deleted, or one not changed yet. */
    case Read;
    /** Another than the row read here: the database has to say it. */
    case Said;
}
