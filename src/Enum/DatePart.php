<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

enum DatePart: string
{
    case Year = 'YEAR';
    case Month = 'MONTH';
    case Day = 'DAY';
    case Hour = 'HOUR';
    case Minute = 'MINUTE';
    case Second = 'SECOND';
    /** After the second: 0 to 999999. */
    case Microsecond = 'MICROSECOND';
    case Quarter = 'QUARTER';
    /** 1 to 53, of ISO: from Monday, the first is the one with 4 January. It is of IsoYear, not of Year. */
    case Week = 'WEEK';
    /** The year the week is of: 2027-01-01 is in week 53 of 2026. */
    case IsoYear = 'ISOYEAR';
    /** 1 to 366 */
    case DayOfYear = 'DOY';
    /** Seconds from 1970-01-01: of a moment from that of UTC, of a time on some clock from midnight on the same one. */
    case Epoch = 'EPOCH';
}
