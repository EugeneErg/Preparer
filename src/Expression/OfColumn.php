<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Schema\ColumnType;

/**
 * A value whose type is known as that of a column, its size, zone and elements too: more than sqlType() says.
 *
 * @internal
 */
interface OfColumn
{
    public function ofColumn(): ColumnType;
}
