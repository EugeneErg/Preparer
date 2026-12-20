<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

/** JSON_QUERY's wrapper (SQL standard): what it does with the items its path finds. */
enum JsonWrapper: string
{
    /** WITHOUT WRAPPER: the one item; more than one is an error. */
    case Without = 'without';
    /** WITH CONDITIONAL WRAPPER: one array or object as it is; anything else in an array. */
    case Conditional = 'conditional';
    /** WITH UNCONDITIONAL WRAPPER (WITH WRAPPER): all the items in an array. */
    case Unconditional = 'unconditional';
}
