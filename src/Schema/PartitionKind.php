<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

enum PartitionKind: string
{
    case Range = 'RANGE';
    case List = 'LIST';
    case Hash = 'HASH';
}
