<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

/** OVERRIDING of an INSERT: whose number an identity column takes. */
enum Overriding: string
{
    /** The one given, also into a GENERATED ALWAYS AS IDENTITY, which takes none otherwise. */
    case System = 'SYSTEM';
    /** The database's: the one given is left out. */
    case User = 'USER';
}
