<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

enum SetOperator: string
{
    case Union = 'UNION';
    case Intersect = 'INTERSECT';
    case Except = 'EXCEPT';
}
