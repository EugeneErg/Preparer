<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

/** What a foreign key does when the referenced row is deleted or its key changes. */
enum ReferenceAction: string
{
    case NoAction = 'NO ACTION';
    case Restrict = 'RESTRICT';
    case Cascade = 'CASCADE';
    case SetNull = 'SET NULL';
    case SetDefault = 'SET DEFAULT';
}
