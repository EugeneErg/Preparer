<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

use EugeneErg\Preparer\Source\Table;

/**
 * One query and all inside it being unwound: its parts find one another here. A query apart — of WITH RECURSIVE, of ON
 * CONFLICT — has nodes of its own, and shares the aliases and the WITH of the statement.
 *
 * @internal
 */
final class Unwinding
{
    public readonly Tree $tree;

    public readonly Sharing $sharing;

    public readonly Copies $copies;

    public readonly Attaching $attaching;

    public readonly Placing $values;

    public readonly Lifting $lifting;

    public readonly Computing $computing;

    public readonly Queries $queries;

    public readonly Changes $changes;

    /** @var array{Table, OldRow}|null the table whose changed rows are returned, and what they were */
    public ?array $old = null;

    /** The table of an upsert, in what it updates. */
    public ?Table $upserted = null;

    public function __construct(public readonly Aliases $aliases, public readonly Entries $entries)
    {
        $this->tree = new Tree($this);
        $this->sharing = new Sharing($this);
        $this->copies = new Copies($this);
        $this->attaching = new Attaching($this);
        $this->values = new Placing($this);
        $this->lifting = new Lifting($this);
        $this->computing = new Computing($this);
        $this->queries = new Queries($this);
        $this->changes = new Changes($this);
    }

    public function apart(): self
    {
        return new self($this->aliases, $this->entries);
    }
}
