<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Function\Call;

/**
 * A path (docs/geometry.md), open or closed — PostgreSQL's path; in MySQL a LINESTRING, a closed one the only
 * line of a MULTILINESTRING.
 */
final readonly class PathType extends PlaneFigureType
{
    /** With the closing part of a closed one. */
    public function length(): NumericType
    {
        return $this->figure()->length();
    }

    /** Whether its last point is joined to the first. */
    public function isClosed(): BooleanType
    {
        return new BooleanType(new Call(Func::PathIsClosed, SqlType::Boolean, null, $this->expression));
    }
}
