<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

/** WITH CHECK OPTION of a view: a row written through it has to be one the view shows. */
enum CheckOption: string
{
    /** By the conditions of the view and of the views under it: what WITH CHECK OPTION alone means. */
    case Cascaded = 'CASCADED';

    /** By the view's own conditions, and those under it that ask for it themselves. */
    case Local = 'LOCAL';
}
