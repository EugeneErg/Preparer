<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

/**
 * Where NULLs go in an order: NULLS FIRST / NULLS LAST of the standard. Unsaid, the standard leaves it to the
 * database; ours is PostgreSQL's in both — NULL is greater than any value: last ascending, first descending.
 */
enum Nulls: string
{
    case First = 'first';
    case Last = 'last';
}
