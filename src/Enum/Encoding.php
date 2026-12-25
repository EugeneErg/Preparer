<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

/** How bytes are written as a text (docs/functions.md). */
enum Encoding: string
{
    /** Two digits for a byte, in small letters. */
    case Hex = 'hex';
    /** In lines of 76 characters, as both databases write it. */
    case Base64 = 'base64';
}
