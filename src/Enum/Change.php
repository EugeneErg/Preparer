<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

/** What happens to a row: a trigger is run at it (docs/triggers.md). */
enum Change: string
{
    case Insert = 'INSERT';
    case Update = 'UPDATE';
    case Delete = 'DELETE';
}
