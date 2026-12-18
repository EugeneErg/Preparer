<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Collections\Hashable;
use EugeneErg\Preparer\Enum\SqlType;

/**
 * A node of an expression tree. Immutable.
 *
 * identity() is structural: two nodes built the same way from the same sources are the same value,
 * so a value needed in several places is selected and lifted once.
 */
interface Expression extends Hashable
{
    public function sqlType(): SqlType;
}
