<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

enum ConstraintKind
{
    case PrimaryKey;
    case Unique;
    case ForeignKey;
    case Check;
}
