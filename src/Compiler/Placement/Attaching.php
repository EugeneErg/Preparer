<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

use EugeneErg\Preparer\Expression\Walk;
use EugeneErg\Preparer\Compiler\Plain;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Equals;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Source;

/**
 * How the sources of a query stand in its FROM: in which order, plain, joined by keys, or LATERAL (docs/placement.md, П2–П3).
 *
 * @internal
 */
final class Attaching
{
    public function __construct(private readonly Unwinding $unwinding)
    {
    }

    /** @return array<int, true> the sources inside, by themselves and as a copy names them */
    private static function inside(Source $source): array
    {
        $own = [];

        foreach (Walk::subtreeSources($source) as $one) {
            $own[spl_object_id($one)] = true;

            foreach ($one instanceof Rows ? [$one->getListed(), ...$one->getHandles()] : [] as $named) {
                $own[spl_object_id($named)] = true;
            }
        }

        return $own;
    }

    /** @return list<Node> children of $q, each after the branches it reads from (П4) */
    public function order(Node $q): array
    {
        $deps = [];
        $fromChildren = array_values(array_filter($q->children, static fn (Node $c): bool => !$c->inline));

        foreach ($fromChildren as $child) {
            $deps[spl_object_id($child)] = [];
            $own = self::inside($child->source);

            foreach ([...Walk::subtreeExpressions($child->source), ...$this->withins($child)] as $expression) {
                foreach (Walk::sources($expression) as $source) {
                    // what is of the branch itself is no other one: also when it is there twice, in two parts of a union
                    if (isset($own[spl_object_id($source)])) {
                        continue;
                    }

                    $node = $this->unwinding->tree->find($child, $source);

                    if ($node === null || !$q->isAncestorOrSelfOf($node) || $node === $q) {
                        continue;
                    }

                    $branch = $this->unwinding->tree->childToward($q, $node);

                    if (!$branch->inline && $branch !== $child && $branch !== $child->original()) {
                        $deps[spl_object_id($child)][spl_object_id($branch)] = true;
                    }
                }
            }
        }

        $ordered = [];
        $placed = [];

        while (count($ordered) < count($fromChildren)) {
            $next = null;

            foreach ($fromChildren as $child) {
                if (!isset($placed[spl_object_id($child)])
                    && array_diff_key($deps[spl_object_id($child)], $placed) === []
                ) {
                    $next = $child;
                    break;
                }
            }

            if ($next === null) {
                throw new PlacementException(PlacementError::DependencyCycle, 'Subqueries of one query refer to each other.');
            }

            $ordered[] = $next;
            $placed[spl_object_id($next)] = true;
        }

        return $ordered;
    }

    /** @return list<Expression> the conditions Correlate queries were attached with, of it and below it */
    private function withins(Node $node): array
    {
        return array_merge($node->within === null ? [] : [$node->within], ...array_map(fn (Node $n): array => $this->withins($n), $node->children));
    }

    /**
     * Conditions of a query that may tie it to the outside: the first source's ON and WHERE.
     *
     * @return list<Expression>
     */
    private function conditions(Rows $query): array
    {
        $result = [];
        $first = $query->getJoins()[0] ?? null;

        if ($first?->on !== null) {
            array_push($result, ...Walk::conjuncts($first->on));
        }

        foreach ($query->getWhere() as $where) {
            array_push($result, ...Walk::conjuncts($where->expression));
        }

        return $result;
    }

    /**
     * @param callable(Source): bool $outside
     * @param list<Source> $own of the subqueries around: theirs, not the outside
     */
    private function deep(Expression $expression, callable $outside, array $own): bool
    {
        foreach (Walk::subqueries($expression) as $query) {
            $inside = [...$own, ...Walk::allSources($query)];

            foreach (Walk::subtreeExpressions($query) as $inner) {
                foreach (Walk::sources($inner) as $source) {
                    if (!in_array($source, $inside, true) && $outside($source)) {
                        return true;
                    }
                }

                if ($this->deep($inner, $outside, $inside)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Decides Plain / Decorrelated / Lateral for a subquery that is not first in its parent's FROM (П3). */
    public function classify(Node $child): void
    {
        if (!$child->isQuery()) {
            return;
        }

        $original = $child->original();
        $query = $child->query();
        $outside = function (Source $s) use ($child, $original): bool {
            $node = $this->unwinding->tree->find($child, $s);

            return $node === null || (!$child->isAncestorOrSelfOf($node) && !$original->isAncestorOrSelfOf($node));
        };
        // also from inside the subqueries of its values and conditions: EXISTS (… = u.id), with u beside this one
        $looksOut = fn (Expression $e): bool => array_filter(Walk::sources($e), $outside) !== [] || $this->deep($e, $outside, []);

        $conditions = [...$this->conditions($query), ...($child->within === null ? [] : Walk::conjuncts($child->within))];
        $correlated = array_values(array_filter($conditions, $looksOut));

        // Everything else in the subtree: its own expressions except the conditions, and all below it.
        $conditionSources = array_filter([$query->getJoins()[0]->on ?? null]);
        foreach ($query->getWhere() as $where) {
            $conditionSources[] = $where->expression;
        }
        $other = array_filter(
            Walk::ownExpressions($query),
            static fn (Expression $e): bool => !in_array($e, $conditionSources, true),
        );
        foreach ($query->getJoins() as $join) {
            array_push($other, ...Walk::subtreeExpressions($join->source));
        }
        foreach ($child->children as $inner) {
            array_push($other, ...$this->withins($inner));
        }

        if ($correlated === [] && array_filter($other, $looksOut) === []) {
            $child->kind = PlacementKind::Plain;

            return;
        }

        $simple = $query->limit === null && $query->offset === 0 && !$query->distinct && $query->getDistinctOn() === []
            && !Walk::aggregates($query) && array_filter($other, $looksOut) === [];
        $keys = [];

        foreach ($correlated as $condition) {
            if (!$simple || !$condition instanceof Equals || count($condition->arguments) !== 2) {
                $simple = false;
                break;
            }

            [$left, $right] = $condition->arguments->toArray();
            $leftOut = $looksOut($left) && Walk::sources($left) !== [] && array_filter(Walk::sources($left), fn ($s) => !$outside($s)) === [];
            $rightOut = $looksOut($right) && Walk::sources($right) !== [] && array_filter(Walk::sources($right), fn ($s) => !$outside($s)) === [];

            if ($leftOut === $rightOut || ($leftOut ? $looksOut($right) : $looksOut($left))) {
                $simple = false;
                break;
            }

            $keys[] = $leftOut ? [$right, $left, false] : [$left, $right, true];
        }

        if (!$simple) {
            $child->kind = PlacementKind::Lateral;

            return;
        }

        $child->kind = PlacementKind::Decorrelated;
        $child->keys = $keys;

        foreach ($correlated as $condition) {
            $child->consumed[(string) $condition->identity()] = true;
        }
    }
}
