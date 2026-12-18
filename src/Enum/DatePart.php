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
}
