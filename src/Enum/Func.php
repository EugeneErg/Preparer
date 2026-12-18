<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

/**
 * Functions rendered by each dialect so that they mean the same (docs/functions.md). Where the
 * databases differ, the dialect writes what gives the same result.
 */
enum Func: string
{
    // numbers
    case Round = 'round';
    case Abs = 'abs';
    case Floor = 'floor';
    case Ceil = 'ceil';
    case Mod = 'mod';
    case Power = 'power';
    case Sqrt = 'sqrt';
    case Sign = 'sign';
    // strings
    case Substring = 'substring';
    case Trim = 'trim';
    case Ltrim = 'ltrim';
    case Rtrim = 'rtrim';
    case Replace = 'replace';
    case Position = 'position';
    case Left = 'left';
    case Right = 'right';
    case Lpad = 'lpad';
    case Rpad = 'rpad';
    case Reverse = 'reverse';
    case Ilike = 'ilike';
    // any type
    case Nullif = 'nullif';
    case Greatest = 'greatest';
    case Least = 'least';
    case Cast = 'cast';
    case Grouping = 'grouping';
    // dates
    case CurrentDate = 'current_date';
    case DateTrunc = 'date_trunc';
    case AddInterval = 'add_interval';
    case Diff = 'diff';
    case DayOfWeek = 'day_of_week';
}
