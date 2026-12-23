<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Plan;

/** What a plan needs of a transaction. Opening it is of who runs the plan. */
enum Transaction
{
    /** One query, whole by itself: in a transaction or not. */
    case Any;

    /** All of its queries or none: in a transaction of their own, or under a savepoint of the one open. */
    case Atomic;

    /** Not in a transaction: the database refuses it there, or commits what was done before it. */
    case Outside;
}
