<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

/** A step of a JSON path that is neither a member nor an index: $doc->path('items', JsonStep::Each, 'price'). */
enum JsonStep: string
{
    /** [*]: each element of the array; of what is not an array, a lax path takes it itself. */
    case Each = '[*]';
}
