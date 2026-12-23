<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\Preparer\Query\Selection;
use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Source\Changed;
use EugeneErg\Preparer\Source\Recursive;
use EugeneErg\Preparer\Type\AbstractType;

/**
 * WITH: queries named beforehand.
 *
 * @internal
 */
final class WithBuilder
{
    /**
     * WITH names in reach, innermost last: lower-case name => what it is and how often it was read.
     *
     * @var list<array<string, CteEntry>>
     */
    private array $ctes = [];

    public function __construct(private readonly Builder $builder, private readonly Tree $tree)
    {
    }

    public function pushWith(?Node $with): bool
    {
        if ($with === null) {
            return false;
        }

        $frame = [];

        foreach ($this->tree->all($with, 'cte') as $cte) {
            $name = strtolower($this->tree->unquote($this->tree->tokens($cte, 'name')[0]->value));

            if (isset($frame[$name])) {
                throw $this->tree->error($cte, sprintf('WITH names "%s" twice.', $name));
            }

            $frame[$name] = new CteEntry($cte, $with->get('recursive') !== null);
        }

        $this->ctes[] = $frame;

        return true;
    }

    public function popWith(bool $pushed): void
    {
        if ($pushed) {
            array_pop($this->ctes);
        }
    }

    /** Before popWith(), when all is built. */
    public function checkRead(bool $pushed): void
    {
        foreach ($pushed ? $this->ctes[count($this->ctes) - 1] ?? [] : [] as $name => $entry) {
            // a query not read is not written; a change left out would be no change
            if ($entry->uses === 0 && $entry->change() !== null) {
                throw $this->tree->error($entry->node, sprintf('Nobody reads "%s", and a change is made with what reads it: write FROM %1$s, or run it by itself.', $name));
            }
        }
    }

    /**
     * A WITH name read in FROM: the query the first time, its reuse() after — the same rows, as the
     * databases compute a WITH entry read twice (docs/syntax.md). Null when no WITH has the name.
     */
    public function cte(string $name, Node $at): SelectQuery|Recursive|Changed|null
    {
        $key = strtolower($name);

        for ($i = count($this->ctes) - 1; $i >= 0; --$i) {
            if (!isset($this->ctes[$i][$key])) {
                continue;
            }

            $entry = $this->ctes[$i][$key];

            if ($entry->self !== null) {
                return $entry->selfUses++ === 0 ? $entry->self : $entry->self->reuse();
            }

            if ($entry->building) {
                throw $this->tree->error($at, sprintf('"%s" reads itself: write WITH RECURSIVE.', $name));
            }

            if ($entry->built === null) {
                $entry->building = true;
                $entry->built = $this->buildCte($entry, $key);
                $entry->building = false;
            }

            return $entry->uses++ === 0 ? $entry->built : $entry->built->reuse();
        }

        return null;
    }

    private function buildCte(CteEntry $entry, string $key): SelectQuery|Recursive|Changed
    {
        $cte = $entry->node;
        $columns = ($list = $this->tree->first($cte, 'columns', false)) === null
            ? null
            : $this->tree->differentNames($this->tree->tokens($list, 'name'));

        if (($change = $entry->change()) !== null) {
            return $this->changed($change, $columns, $key);
        }

        $body = $this->tree->first($cte, 'query');
        $this->tree->withoutList($body);
        $parts = [$this->tree->nodes($body)[$this->tree->first($body, 'with', false) === null ? 0 : 1], ...array_map(fn (Node $u): Node => $this->tree->nodes($u)[0], $this->tree->all($body, 'union'))];

        if ($entry->recursive && count($parts) === 2 && $parts[0]->name === 'select' && $parts[1]->name === 'select' && $this->mentions($parts[1], $key)) {
            $union = $this->tree->all($body, 'union')[0];
            $op = ($token = $union->get('op')) instanceof Token ? strtoupper(trim($token->value)) : 'UNION';

            if ($op !== 'UNION') {
                throw $this->tree->error($union, 'A recursive query is anchor UNION [ALL] step.');
            }

            $anchor = $this->named($parts[0], $columns);
            $names = array_map('strval', array_keys($anchor->getSelect()));
            $step = $parts[1];

            return Recursive::of(
                new Selection($anchor),
                function (Recursive $self) use ($entry, $step, $names): Selection {
                    $entry->self = $self;

                    try {
                        return new Selection($this->named($step, $names));
                    } finally {
                        $entry->self = null;
                    }
                },
                $union->get('all') === null,
            );
        }

        return $this->columnsNamed($body, $columns, null);
    }

    /** @param list<string>|null $columns */
    private function changed(Node $node, ?array $columns, string $name): Changed
    {
        $change = $node->name === 'insert' ? $this->builder->changes->insert($node) : $this->builder->changes->modifying($node);

        if ($change->getReturning() === []) {
            throw $this->tree->error($node, sprintf('"%s" is read by what the change returns: add RETURNING id, ….', $name));
        }

        if ($columns !== null) {
            throw $this->tree->error($node, sprintf('Name the columns where they are returned: RETURNING id AS %s.', $columns[0]));
        }

        return $change->rows();
    }

    /**
     * WITH x (a, b) AS (query), (query) x (a, b): the columns by their places; null — as written.
     *
     * @param list<string>|null $columns
     */
    public function columnsNamed(Node $body, ?array $columns, ?Scope $outer): SelectQuery
    {
        $select = $this->tree->nodes($body)[0];

        if ($select->name === 'select' && $this->tree->all($body, 'union') === []) {
            return $this->named($select, $columns, $outer);
        }

        // A union in WITH: read through a query over it, so that it can be read again.
        $this->builder->queries->namelessSelect = $columns === null ? $this->builder->queries->namelessSelect : $this->firstSelect($body);
        $query = $this->builder->queries->asQuery($this->builder->queries->query($body, $outer));

        if ($columns === null) {
            return $query;
        }

        if (count($columns) !== count($query->getSelect())) {
            throw $this->tree->error($body, sprintf('%d column names for %d columns.', count($columns), count($query->getSelect())));
        }

        return $query->renamed($columns);
    }

    /** The part that names the columns of a set of queries, in its brackets and after its WITH too. */
    private function firstSelect(Node $body): Node
    {
        foreach ($this->tree->nodes($body) as $part) {
            if ($part->name !== 'with') {
                return $part->name === 'part' ? $this->firstSelect($this->tree->nodes($part)[0]) : $part;
            }
        }

        return $body;
    }

    /** @param list<string>|null $names the columns, in the order of the select list; null — as written */
    private function named(Node $select, ?array $names, ?Scope $outer = null): SelectQuery
    {
        if ($names === null) {
            return $this->builder->queries->select($select, $outer);
        }

        $items = [];
        $query = $this->builder->queries->select($select, $outer, $items);

        if (count($items ?? []) !== count($names)) {
            throw $this->tree->error($select, sprintf('%d column names for %d columns.', count($names), count($items ?? [])));
        }

        return $query->listed(array_combine($names, array_map(static fn (array $item): AbstractType => $item[0], $items ?? [])));
    }

    /** The name is read somewhere in the node (a recursive step reads its own query). */
    private function mentions(Node $node, string $key): bool
    {
        foreach ($node->children as $child) {
            if ($child instanceof Token ? $child->name === 'name' && strtolower($this->tree->unquote($child->value)) === $key : $this->mentions($child, $key)) {
                return true;
            }
        }

        return false;
    }
}
