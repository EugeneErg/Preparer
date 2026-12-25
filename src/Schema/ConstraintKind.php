<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

enum ConstraintKind
{
    case PrimaryKey;
    case Unique;
    case ForeignKey;
    case Check;
    /** UNIQUE (a, b WITHOUT OVERLAPS): no two rows of equal a have ranges b that overlap. */
    case Exclusion;
}
