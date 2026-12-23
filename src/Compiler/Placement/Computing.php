<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

use EugeneErg\Preparer\Compiler\Plain;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Expression\Aggregate\Aggregate;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\AllOf;
use EugeneErg\Preparer\Expression\Function\AnyOf;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\CaseWhen;
use EugeneErg\Preparer\Expression\Function\Coalesce;
use EugeneErg\Preparer\Expression\Function\FunctionCall;
use EugeneErg\Preparer\Expression\Function\Lower;
use EugeneErg\Preparer\Expression\Function\Upper;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\WindowFunction;
use EugeneErg\Preparer\Query\Join;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Type\AbstractType;

/**
 * At which level a costly value is computed (docs/placement.md, П9): in the subquery its columns are of, when that is
 * never more work than where it is written.
 *
 * How many rows there are only the database knows. But a step either may lose rows — WHERE, JOIN, LIMIT — or may not:
 * LEFT JOIN and CORRELATE. With none of the first between the subquery and the result, every row of the subquery is
 * computed outside at least once, so inside it is once at most.
 *
 * @internal
 */
final class Computing
{
    /** @var \WeakMap<SelectQuery, array<string, int>> how many times each costly value is computed for every row of a query */
    private \WeakMap $reads;

    public function __construct(private readonly Unwinding $unwinding)
    {
        $this->reads = new \WeakMap();
    }

    /** The column of the subquery that computes it; null — it is computed where it is written. */
    public function inside(Node $q, FunctionCall $value): ?Plain\Value
    {
        if (!self::costs($value) || !self::safe($value) || !$q->isQuery()) {
            return null;
        }

        $first = $q->children[0] ?? null;
        $reads = $this->readsOf($q->query())[$value->identity()] ?? 0;
        $multiplied = array_filter($q->query()->getJoins(), static fn (Join $j): bool => $j->type === JoinType::Left) !== [];

        if ($first === null || $reads < ($multiplied ? 1 : 2) || !$this->isOf($first, $value) || !self::apart($first)
            || Walk::aggregates($first->query()) && !$this->unwinding->lifting->isGrouped($first, $value) || !self::keepsRows($q)) {
            return null;
        }

        // beside groups a value from below is no longer what they are grouped by, unless it is that itself
        $keys = array_map(static fn (AbstractType $key): string => (string) $key->expression->identity(), $q->query()->getGroupBy());

        if ($keys !== [] && !in_array((string) $value->identity(), $keys, true)) {
            return null;
        }

        return $this->unwinding->lifting->ask($first, $value, new Plain\Applied($value, $this->unwinding->values->all($first, $value->arguments->toArray())));
    }

    /** All its columns are from inside $child. */
    private function isOf(Node $child, FunctionCall $value): bool
    {
        $sources = Walk::sources($value);

        foreach ($sources as $source) {
            $node = $this->unwinding->tree->find($child, $source);

            if ($node === null || $node === $child || !$child->isAncestorOrSelfOf($node)) {
                return false;
            }
        }

        return $sources !== [];
    }

    /**
     * A subquery the databases compute by itself: grouped, or cut off. Any other they merge with the query around it,
     * and compute the value at each place whatever is written. Cut off by an order it computes its list for the rows
     * that are thrown away, too.
     */
    private static function apart(Node $node): bool
    {
        if (!$node->isQuery() || $node->inline || $node->groupedForParent || $node->sharedWith !== null || $node->originalOf !== null) {
            return false;
        }

        $query = $node->query();
        $cut = $query->limit !== null || $query->offset > 0;

        return !$query->distinct && $query->getDistinctOn() === [] && $query->offset === 0
            && ($cut ? $query->getOrderBy() === [] : Walk::aggregates($query));
    }

    /** Every row of its first source comes to the result, once or more: through this query and all around it. */
    private static function keepsRows(Node $node): bool
    {
        for ($n = $node; $n !== null; $n = $n->parent) {
            if (!$n->isQuery() || $n->inline || $n->filter || $n->groupedForParent || $n->sharedWith !== null || $n->originalOf !== null || $n->within !== null
                || $n->parent !== null && ($n->parent->children[0] ?? null) !== $n) {
                return false;
            }

            $query = $n->query();

            if ($query->getWhere() !== [] || $query->getHaving() !== [] || $query->limit !== null || $query->offset > 0 || $query->getDistinctOn() !== []) {
                return false;
            }

            foreach ($query->getJoins() as $i => $join) {
                if ($i === 0 ? $join->on !== null : !in_array($join->type, [JoinType::Left, JoinType::Correlate], true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** Measured to be worth it (docs/placement.md, П9); arithmetic and the like are not. */
    private static function costs(FunctionCall $value): bool
    {
        return $value instanceof Call && in_array($value->fn, [Func::RegexMatch, Func::RegexReplace, Func::RegexSubstr], true);
    }

    /** It cannot fail of one row and not of another: what a CASE keeps from it is computed inside too. */
    private static function safe(Expression $value): bool
    {
        return match (true) {
            $value instanceof Field, $value instanceof Literal => true,
            $value instanceof Lower, $value instanceof Upper => $value->arguments->all(static fn (Expression $e): bool => self::safe($e)),
            $value instanceof FunctionCall && self::costs($value) => $value->arguments->toArray()[1] instanceof Literal && self::safe($value->arguments->toArray()[0]),
            default => false,
        };
    }

    /** @return array<string, int> */
    private function readsOf(SelectQuery $query): array
    {
        if (!isset($this->reads[$query])) {
            $reads = [];

            foreach ([...array_values($query->getSelect()), ...$query->getGroupBy()] as $value) {
                self::count($value->expression, $reads);
            }

            foreach ($query->getOrderBy() as $order) {
                self::count($order->value, $reads);
            }

            $this->reads[$query] = $reads;
        }

        return $this->reads[$query];
    }

    /** @param array<string, int> $reads */
    private static function count(Expression $expression, array &$reads): void
    {
        if ($expression instanceof FunctionCall && self::costs($expression)) {
            $reads[$expression->identity()] = ($reads[$expression->identity()] ?? 0) + 1;
        }

        // computed for some of the rows only
        $sometimes = $expression instanceof CaseWhen || $expression instanceof Coalesce || $expression instanceof AllOf || $expression instanceof AnyOf
            || $expression instanceof Aggregate && $expression->filter !== null || $expression instanceof WindowFunction && $expression->filter !== null;

        foreach (match (true) {
            $sometimes => [],
            $expression instanceof FunctionCall => $expression->arguments->toArray(),
            $expression instanceof Aggregate => $expression->parts(),
            $expression instanceof WindowFunction => Walk::windowParts($expression),
            default => [],
        } as $part) {
            self::count($part, $reads);
        }
    }
}
