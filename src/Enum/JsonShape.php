<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

/** What IS JSON accepts: any JSON value, or only an object, an array, a scalar. */
enum JsonShape: string
{
    case Value = 'value';
    case Object = 'object';
    case Array = 'array';
    case Scalar = 'scalar';
}
