<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

use EugeneErg\Preparer\Expression\Walk;
use EugeneErg\Preparer\Compiler\Placement\Repeat;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Equals;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Source;

/**
 * Queries read once more by the compiler: grouped for an aggregate, or on their own inside an expression.
 *
 * @internal
 */
final class Copies
{
    /** @var array<string, Node> */
    private array $copies = [];

    /** @var array<int, Node> */
    private array $ownReadings = [];

    public function __construct(private readonly Unwinding $unwinding)
    {
    }

    /**
     * The rows attached as Correlate, read inside an expression: a value, EXISTS. Joined as well (for their aggregates),
     * they are there grouped and without their link, which is the ON of the join — so here it is another reading of them.
     */
    public function onItsOwn(Node $context): Node
    {
        if ($context->inline || $context->joinType !== JoinType::Correlate && $context->tally === null) {
            return $context;
        }

        // nothing but values of it: it is not joined, the one reading is this
        if ($context->tally === null && $context->isQuery() && !$context->query()->isOne() && !$this->unwinding->tree->isAggregated($context->source)
            && ($context->children[0] ?? null)?->tally !== $context) {
            return $context;
        }

        return $this->ownReadings[spl_object_id($context)] ??= (function () use ($context): Node {
            $copy = $this->cloneNode($context, $context->parent, JoinType::Correlate);
            $copy->inline = true;

            return $copy;
        })();
    }

    private function cloneNode(Node $context, ?Node $parent, JoinType $type): Node
    {
        $copy = new Node($context->source, $parent, $this->unwinding->tree->nextAlias(), $type, null, true);
        $copy->originalOf = $context;
        $copy->within = $context->within;
        $clones = [spl_object_id($context) => $copy];
        $this->copyChildren($context, $copy, $copy, $clones);

        // Inside copies of queries (and for their handles from of()), sources are the clones too.
        foreach ($this->unwinding->tree->descendants($context) as $original) {
            if ($original->occurrence) {
                $scope = $clones[spl_object_id($original)];

                foreach ($original->copyNodes as $id => $node) {
                    if (isset($clones[spl_object_id($node)])) {
                        $scope->copyNodes[$id] = $clones[spl_object_id($node)];
                    }
                }
            }
        }

        return $copy;
    }

    public function copyFor(Node $q, Node $context): Node
    {
        $key = spl_object_id($q) . ':' . spl_object_id($context);

        if (!isset($this->copies[$key])) {
            if (Repeat::differs($context->query()->getOrigin() ?? $context->query())) {
                throw new PlacementException(
                    PlacementError::FeatureNotSupported,
                    'An aggregate of a subquery with randomness, joined normally: it would be counted over another evaluation. Join it as Correlate, or aggregate inside it.',
                );
            }

            if (Walk::counted($context->query())) {
                throw new PlacementException(PlacementError::LiftThroughDistinctOrGroup, 'An aggregate over a subquery with limit, offset or distinct that is joined and multiplies the rows: attach it as Correlate, or aggregate (new Rows())->from($sub).');
            }

            // The ON it was joined with becomes its keys: the copy is grouped by them, one row per match.
            $copy = $this->cloneNode($context, $q, $context->joinType);
            $copy->groupedForParent = true;
            $copy->onKeys = $context->on === null ? [] : $this->keysOf($copy, $context->on);
            $q->children[] = $copy;
            $this->copies[$key] = $copy;
        }

        return $this->copies[$key];
    }

    /** @param array<int, Node> $clones original node id => its clone */
    private function copyChildren(Node $from, Node $to, Node $scope, array &$clones): void
    {
        foreach ($from->children as $child) {
            $clone = new Node($child->source, $to, $this->unwinding->tree->nextAlias(), $child->joinType, $child->on, true);
            $clone->inline = $child->inline;
            $clone->filter = $child->filter;
            $clone->occurrence = $child->occurrence;
            $clone->within = $child->within;
            $clones[spl_object_id($child)] = $clone;
            $scope->copyNodes[spl_object_id($child->source)] = $clone;
            $to->children[] = $clone;
            $this->copyChildren($child, $clone, $child->occurrence ? $clone : $scope, $clones);
        }
    }

    /**
     * inner = outer AND …: the keys an aggregate copy is grouped by and joined on. Any other condition
     * would need the copy per parent row, where it is not grouped by anything (E4).
     *
     * @return list<array{Expression, Expression, bool}>
     */
    private function keysOf(Node $copy, Expression $on): array
    {
        $inside = function (Expression $e) use ($copy): ?bool {
            $sources = Walk::sources($e);

            if ($sources === []) {
                return null;
            }

            $in = array_map(function (Source $s) use ($copy): bool {
                $node = $this->unwinding->tree->find($copy, $s);

                return $node !== null && $copy->isAncestorOrSelfOf($node);
            }, $sources);

            return count(array_unique($in)) === 1 ? $in[0] : null;
        };
        $keys = [];

        foreach (Walk::conjuncts($on) as $condition) {
            [$left, $right] = $condition instanceof Equals && count($condition->arguments) === 2 ? $condition->arguments->toArray() : [null, null];
            $leftIn = $left === null ? null : $inside($left);
            $rightIn = $right === null ? null : $inside($right);

            if ($left === null || $right === null || $leftIn === null || $rightIn === null || $leftIn === $rightIn) {
                throw new PlacementException(
                    PlacementError::LiftThroughDistinctOrGroup,
                    'An aggregate of a subquery joined on a condition other than "its value = an outer value": put the condition inside the subquery.',
                );
            }

            $keys[] = $leftIn ? [$left, $right, true] : [$right, $left, false];
        }

        return $keys;
    }
}
