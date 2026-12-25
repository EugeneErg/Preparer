<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

/** What is done to a partition in AlterTable, or one of all that is left (docs/partitions.md). */
enum Partition
{
    case Rest;
    case Drop;
    case Detach;

    /** For the rows of no other partition: DEFAULT. PostgreSQL's; in MySQL the last range is without an upper end. */
    public static function rest(): self
    {
        return self::Rest;
    }

    /** With all its rows, at once. */
    public static function drop(): self
    {
        return self::Drop;
    }

    /** It becomes a table of its own, events_y2024, with its rows. */
    public static function detach(): self
    {
        return self::Detach;
    }
}
