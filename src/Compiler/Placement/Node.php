<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

use EugeneErg\Preparer\Compiler\Plain;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Union;

/**
 * One occurrence of a source in the tree being compiled, with the state the placement collects for it.
 * Internal to the compiler.
 *
 * @internal
 */
final class Node
{
    /** How its columns are read by others. */
    public Plain\Place $place;


    /** @var list<Node> in from() order (copies made by the compiler come last) */
    public array $children = [];

    /** @var array<string, array{string, Plain\Value}> values lifted out of this subquery: identity => [name, value] */
    public array $columns = [];

    public int $columnCounter = 0;

    /** A column of its own select list is read outside: it is joined, though nothing is lifted. */
    public bool $read = false;

    /** This subquery is grouped by its correlation keys for its parent (Correlate, or a copy for an aggregate). */
    public bool $groupedForParent = false;

    public PlacementKind $kind = PlacementKind::Plain;

    /** Not in FROM: rendered inside an expression — EXISTS (…) when $filter, a scalar (SELECT …) otherwise. */
    public bool $inline = false;

    public bool $filter = false;

    /** @var list<array{Expression, Expression, bool}> [inner, outer, inner is the left operand] */
    public array $keys = [];

    /** @var list<array{Expression, Expression, bool}> a grouped copy's keys from the ON it was joined with */
    public array $onKeys = [];

    /** @var array<string, true> identities of conditions turned into keys */
    public array $consumed = [];

    /** @var array<string, SqlType> for a union: the columns asked for, in order */
    public array $unionColumns = [];

    public bool $unionKey = false;

    /** A copy() / reuse() of a query, or the hidden body of a WITH entry: its sources resolve to its own nodes. */
    public bool $occurrence = false;

    /** Read from a WITH entry: its values are lifted out of that entry's body (this node). */
    public ?Node $sharedWith = null;

    /** For the body of a WITH entry: computed once for sure (true), or left to the planner (false). */
    public ?bool $once = null;

    /** For a compiler-made copy: the node it copies. */
    public ?Node $originalOf = null;

    /** Of a Correlate query whose rows are counted off (limit, distinct): the query around it that takes its aggregates. */
    public ?self $tally = null;

    /** Of a Correlate query: the condition it was attached with, which is one of its own rows (WHERE), not of a JOIN. */
    public ?Expression $within = null;

    /** @var array<int, Node> for a copy: source id => node of the copy's own subtree */
    public array $copyNodes = [];

    public function __construct(
        public readonly Source $source,
        public readonly ?Node $parent,
        public readonly ?string $alias,
        public readonly JoinType $joinType = JoinType::Inner,
        public readonly ?Expression $on = null,
        public readonly bool $hidden = false,
    ) {
        $this->place = new Plain\Place($alias ?? '');
    }

    public function query(): SelectQuery
    {
        if (!$this->source instanceof SelectQuery) {
            throw new \LogicException('Not a query node.');
        }

        return $this->source;
    }

    public function isQuery(): bool
    {
        return $this->source instanceof SelectQuery;
    }

    public function isUnion(): bool
    {
        return $this->source instanceof Union;
    }

    public function isUnionPart(): bool
    {
        return $this->parent !== null && $this->parent->isUnion();
    }

    public function isAncestorOrSelfOf(self $node): bool
    {
        for ($n = $node; $n !== null; $n = $n->parent) {
            if ($n === $this) {
                return true;
            }
        }

        return false;
    }

    /** Joined so that a row of its parent may have none of its rows. */
    public function mayLack(): bool
    {
        return in_array($this->joinType, [JoinType::Left, JoinType::Full, JoinType::Correlate], true)
            || array_filter($this->parent === null ? [] : $this->parent->children, fn (Node $n): bool => $n !== $this && in_array($n->joinType, [JoinType::Right, JoinType::Full], true)) !== [];
    }

    /** The original node of this subtree (itself, unless it is a compiler-made copy). */
    public function original(): self
    {
        return $this->originalOf ?? $this;
    }
}
