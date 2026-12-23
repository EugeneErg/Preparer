<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Source\Changed;
use EugeneErg\Preparer\Source\Recursive;

/**
 * One name of a WITH in the string syntax, as it is being read.
 *
 * @internal
 */
final class CteEntry
{
    public SelectQuery|Recursive|Changed|null $built = null;

    public int $uses = 0;

    public bool $building = false;

    /** While its recursive step is built: the query the step reads. */
    public ?Recursive $self = null;

    public int $selfUses = 0;

    public function __construct(public readonly Node $node, public readonly bool $recursive)
    {
    }

    /** DELETE … RETURNING …, when it is one. */
    public function change(): ?Node
    {
        foreach ($this->node->children as $child) {
            if ($child instanceof Node && in_array($child->name, ['insert', 'update', 'delete'], true)) {
                return $child;
            }
        }

        return null;
    }
}
