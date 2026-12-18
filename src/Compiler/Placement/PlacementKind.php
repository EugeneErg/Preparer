<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

/**
 * How a subquery is attached to its parent (docs/placement.md, П3).
 *
 * @internal
 */
enum PlacementKind
{
    /** No references outside itself. */
    case Plain;
    /** References outside only through equalities: they become JOIN ... ON keys. */
    case Decorrelated;
    /** Anything else that looks outside: LATERAL. */
    case Lateral;
}
