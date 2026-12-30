<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

use EugeneErg\Preparer\Expression\Walk;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\SetOperator;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\Not;
use EugeneErg\Preparer\Source\Changed;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Union;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use InvalidArgumentException;
use LogicException;

/**
 * The queries and sources of a statement as a tree of nodes: which one an object is, seen from where it is written.
 *
 * @internal
 */
final class Tree
{
    /** @var array<int, Node> source id => node */
    private array $nodes = [];

    /** @var list<Node> */
    private array $occurrences = [];

    /** @var array<int, true> */
    private array $aggregated = [];

    public function __construct(private readonly Unwinding $unwinding)
    {
    }

    /** @param list<Expression> $more what the statement reads besides its query: SET, RETURNING */
    public function tree(Rows $root, array $more = []): Node
    {
        foreach ([...Walk::subtreeExpressions($root), ...$more] as $expression) {
            foreach (Walk::contexts($expression) as $context) {
                $this->aggregated[spl_object_id($context)] = true;
            }
        }

        $rootNode = new Node($root, null, null);
        $this->nodes[spl_object_id($root)] = $this->nodes[spl_object_id($root->getListed())] = $this->nodes[spl_object_id($root->rows())] = $rootNode;

        if ($root->getOrigin() !== null) {
            $rootNode->occurrence = true;
            $rootNode->copyNodes[spl_object_id($root->getOrigin())] = $rootNode;
            $this->occurrences[] = $rootNode;
        }

        $this->buildChildren($rootNode, $rootNode->occurrence ? $rootNode : null);
        $this->unwinding->sharing->planSharing($rootNode);

        return $rootNode;
    }

    public function nextAlias(): string
    {
        return $this->unwinding->aliases->next();
    }

    /** Somewhere in the statement an aggregate over its rows is taken. */
    public function isAggregated(Source $source): bool
    {
        return isset($this->aggregated[spl_object_id($source instanceof Rows ? $source->rows() : $source)]) || isset($this->aggregated[spl_object_id($source)]);
    }

    /** @return list<Node> */
    public function descendants(Node $node): array
    {
        $result = [$node];

        foreach ($node->children as $child) {
            array_push($result, ...$this->descendants($child));
        }

        return $result;
    }

    /** @param Node|null $scope the nearest occurrence: sources inside it are its own nodes */
    public function buildChildren(Node $node, ?Node $scope = null): void
    {
        $source = $node->source;

        if ($source instanceof Union) {
            // UNION compares whole rows: also by the columns nobody reads outside
            foreach ($source->distinct && $source->getOperator() === SetOperator::Union ? $source->all() : [] as $name => $value) {
                if (array_filter($source->parts, static fn (Rows $part): bool => !isset($part->getSelect()[$name])) === []) {
                    $node->unionColumns[$name] = $value->expression->sqlType();
                }
            }

            foreach ($source->parts as $part) {
                $child = new Node($part, $node, $this->nextAlias());
                $known = $scope === null ? $this->nodes : $scope->copyNodes;

                // rows taken twice, a list from each: nothing outside reads what is inside a part, so each has its own
                if (array_filter(Walk::allSources($part), static fn (Source $s): bool => isset($known[spl_object_id($s)])) !== []) {
                    $child->occurrence = true;
                    $child->copyNodes[spl_object_id($part)] = $child->copyNodes[spl_object_id($part->getListed())] = $child->copyNodes[spl_object_id($part->rows())] = $child;
                } else {
                    $this->register($child, $scope);
                }

                $node->children[] = $child;
                $this->buildChildren($child, $child->occurrence ? $child : $scope);
            }

            return;
        }

        if (!$source instanceof Rows) {
            return;
        }

        foreach ($source->getJoins() as $join) {
            if ($join->type === JoinType::Correlate && !$join->source instanceof Rows) {
                // A table attached as Correlate: its condition goes inside, one value per parent row.
                $wrapper = (new Rows())->from($join->source, $join->on === null ? null : new BooleanType($join->on));
                $child = $this->register(new Node($wrapper, $node, $this->nextAlias(), JoinType::Correlate), $scope);
            } else {
                $within = $join->type === JoinType::Correlate && $join->on !== null
                    ? $this->within($join->source, $join->on) : null;

                if ($join->type === JoinType::Correlate && $this->isAggregated($join->source) && Walk::counted($join->source)) {
                    // COUNT of the last three orders: over a query of them, not in it, where it would count them all
                    $child = $this->register(new Node((new Rows())->from($join->source), $node, $this->nextAlias(), JoinType::Correlate, $within === null ? $join->on : null), $scope);
                    $node->children[] = $child;
                    $this->buildChildren($child, $child->occurrence ? $child : $scope);
                    $child->children[0]->within = $within;
                    $child->children[0]->tally = $child;

                    continue;
                }

                $child = $this->register(new Node($join->source, $node, $this->nextAlias(), $join->type, $within === null ? $join->on : null), $scope);
                $child->within = $within ?? ($scope === null ? null : ($this->nodes[spl_object_id($join->source)] ?? null)?->within);
            }

            $node->children[] = $child;
            $this->buildChildren($child, $child->occurrence ? $child : $scope);
        }

        foreach (Walk::ownExpressions($source) as $expression) {
            foreach (Walk::subqueries($expression) as $subquery) {
                $existing = $scope === null ? ($this->nodes[spl_object_id($subquery)] ?? null) : ($scope->copyNodes[spl_object_id($subquery)] ?? null);

                if ($existing !== null && ($existing->parent === $node || $existing->joinType === JoinType::Correlate || $existing->tally !== null)) {
                    continue; // the same EXISTS used twice in one query; or the rows attached as Correlate: see onItsOwn()
                }

                $child = $this->register(new Node($subquery, $node, $this->nextAlias()), $scope);
                $child->inline = true;
                $child->filter = true;
                // some(), every() of rows attached as Correlate: read once more, by nodes of its own
                $child->occurrence = $child->occurrence || array_filter($subquery->getJoins(), function (\EugeneErg\Preparer\Query\Join $j) use ($scope): bool {
                    $attached = ($scope === null ? $this->nodes : $scope->copyNodes)[spl_object_id($j->source)] ?? null;

                    return $attached !== null && ($attached->joinType === JoinType::Correlate || $attached->tally !== null);
                }) !== [];
                $node->children[] = $child;
                $this->buildChildren($child, $child->occurrence ? $child : $scope);
            }
        }
    }

    /**
     * The condition of ->from($sub, $on, JoinType::Correlate): which rows of $sub are of this row of the parent, so
     * it goes inside $sub, as its WHERE does (C8). Null — it stays outside: of one row ($sub's limit: 1) it asks
     * whether that very row fits.
     */
    private function within(Rows $query, Expression $on): ?Expression
    {
        if ($query->isOne() && $query->offset === 0) {
            return null;
        }

        $refused = match (true) {
            $query->limit !== null || $query->offset !== 0 => 'the rows are counted off (limit, offset) before it',
            $query->getDistinctOn() !== [] && array_filter(
                Walk::sources($on),
                static fn (Source $s): bool => in_array($s, Walk::subtreeSources($query), true) && array_diff(
                    Walk::columnsOf($on, $s),
                    ...array_map(static fn (AbstractType $v): array => $v->expression instanceof Field ? Walk::columnsOf($v->expression, $s) : [], $query->getDistinctOn()),
                ) !== [],
            ) !== [] => 'the first rows are chosen (DISTINCT ON) before it',
            Walk::countsOf($on, $query), Walk::windowsOf($on, $query) => 'it asks for an aggregate or a window of the subquery',
            Walk::subqueries($on) !== [] => 'it has a subquery of its own',
            $query->getGroupBy() !== [] || $query->getGrouping() !== null => array_filter(
                Walk::sources($on),
                static fn (Source $s): bool => in_array($s, Walk::subtreeSources($query), true) && array_diff(
                    Walk::columnsOf($on, $s),
                    ...array_map(static fn (AbstractType $g): array => $g->expression instanceof Field ? Walk::columnsOf($g->expression, $s) : [], $query->getGroupBy()),
                ) !== [],
            ) !== [] ? 'the subquery is not grouped by what it compares' : null,
            default => null,
        };

        return $refused === null ? $on : throw new PlacementException(
            PlacementError::LiftThroughDistinctOrGroup,
            sprintf('The condition of a correlated subquery stands outside it, and %s: put it into the where() of the subquery.', $refused),
        );
    }

    /**
     * Inside an occurrence (copy, reuse, a WITH body) a source is that occurrence's own node, and so is
     * every handle of it from of(); elsewhere it is the statement's.
     */
    private function register(Node $node, ?Node $scope = null): Node
    {
        $id = spl_object_id($node->source);

        if ($node->source instanceof Rows && $node->source->isHandle()) {
            throw new InvalidArgumentException('A source from of() is read, not put into from(): put the copy itself there.');
        }

        if ($node->source instanceof Rows && $node->source->getOrigin() !== null) {
            $node->occurrence = true;
            $node->copyNodes[spl_object_id($node->source->getOrigin())] = $node; // its own aggregates and windows
            $node->copyNodes[spl_object_id($node->source->getListed())] = $node;
            $this->occurrences[] = $node;
        }

        $map = $scope === null ? $this->nodes : $scope->copyNodes;

        if (isset($map[$id])) {
            throw new PlacementException(PlacementError::SourceUsedTwice, 'A source object occurs twice in the query.');
        }

        // the rows of a change are read by the columns of its table
        foreach ($node->source instanceof Changed && !$node->source->named ? $node->source->change->sources() : [] as $source) {
            if (isset($map[spl_object_id($source)])) {
                throw new PlacementException(PlacementError::SourceUsedTwice, 'A table is read beside its own changed rows: which of the two a column is of is not known. Read its copy(), or change the copy.');
            }

            if ($scope === null) {
                $this->nodes[spl_object_id($source)] = $node;
            } else {
                $scope->copyNodes[spl_object_id($source)] = $node;
            }
        }

        // the rows of a query with a list are what its values point at
        $rows = $node->source instanceof Rows ? spl_object_id($node->source->rows()) : $id;

        if ($scope === null) {
            $this->nodes[$rows] ??= $node;

            return $this->nodes[$id] = $node;
        }

        $scope->copyNodes[$rows] ??= $node;
        $scope->copyNodes[$id] = $node;
        $handle = $scope->isQuery() ? ($scope->query()->getHandles()[$id] ?? null) : null;

        if ($handle !== null) {
            $scope->copyNodes[spl_object_id($handle)] = $node;
            $this->nodes[spl_object_id($handle)] = $node;
        }

        return $node;
    }

    /**
     * The node of a source as seen from $from: inside a copy, the copy's own; else the statement's — the
     * query itself when it is there; else the one copy that has it. Several copies and not the query
     * itself: which one is meant is not guessed (E18).
     */
    public function find(Node $from, Source $source): ?Node
    {
        $id = spl_object_id($source);

        for ($n = $from; $n !== null; $n = $n->parent) {
            if (($n->originalOf !== null || $n->occurrence) && isset($n->copyNodes[$id])) {
                return $n->copyNodes[$id];
            }
        }

        if (isset($this->nodes[$id])) {
            return $this->nodes[$id];
        }

        $found = [];

        foreach ($this->occurrences as $occurrence) {
            $node = $occurrence->copyNodes[$id] ?? ($occurrence->query()->getOrigin() === $source ? $occurrence : null);

            if ($node !== null) {
                $found[spl_object_id($node)] = $node;
            }
        }

        if (count($found) > 1) {
            throw new PlacementException(PlacementError::AmbiguousCopy, 'A source of a query used through several copies.');
        }

        return $found === [] ? null : array_values($found)[0];
    }

    /** The child of $ancestor on the way down to $node. */
    public function childToward(Node $ancestor, Node $node): Node
    {
        for ($n = $node; $n->parent !== null; $n = $n->parent) {
            if ($n->parent === $ancestor) {
                if ($ancestor->isUnion()) {
                    throw new LogicException('Values from inside a union part are used through the union itself.');
                }

                return $n;
            }
        }

        throw new LogicException('Not a descendant.');
    }

    public function commonAncestor(Node $a, Node $b): Node
    {
        for ($n = $a; $n !== null; $n = $n->parent) {
            if ($n->isAncestorOrSelfOf($b)) {
                return $n;
            }
        }

        throw new LogicException('Nodes of different trees.');
    }
}
