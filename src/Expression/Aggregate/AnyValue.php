<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Aggregate;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Source\Rows;

/** ANY_VALUE(x): one of the values that are not NULL, whichever; NULL when there are none. */
final readonly class AnyValue extends Aggregate
{
    public function __construct(Rows $context, public Expression $of, ?Expression $filter = null)
    {
        parent::__construct($context, $of, false, $filter);
    }

    public function sqlType(): SqlType
    {
        return $this->of->sqlType();
    }
}
