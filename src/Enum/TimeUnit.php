<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

enum TimeUnit: string
{
    case Second = 'second';
    case Minute = 'minute';
    case Hour = 'hour';
    case Day = 'day';
    case Week = 'week';
    case Month = 'month';
    case Quarter = 'quarter';
    case Year = 'year';
}
