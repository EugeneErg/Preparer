<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Access;

use EugeneErg\Preparer\Query\Statement;

/** Users, roles and rights: compiled to one statement or several, run in order (docs/access.md). */
interface AccessStatement extends Statement
{
}
