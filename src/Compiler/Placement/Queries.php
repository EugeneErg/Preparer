<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

use EugeneErg\Preparer\Expression\Function\Not;
use EugeneErg\Preparer\Expression\Function\AnyOf;
use EugeneErg\Preparer\Expression\Walk;
use EugeneErg\Preparer\Compiler\Plain;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\SetOperator;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Equals;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Changed;
use EugeneErg\Preparer\Source\Recursive;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Union;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Source\View;
use EugeneErg\Preparer\Type\AbstractType;
use LogicException;

/**
 * A query of the user → an ordinary SELECT.
 *
 * @internal
 */
final class Queries
{
    public function __construct(private readonly Unwinding $unwinding)
    {
    }

    /**
     * @param (\Closure(): array<Plain\Value>)|null $values the list to use instead of the query's own
     */
    public function build(Node $q, ?\Closure $values = null, bool $bare = false): Plain\Select
    {
        $query = $q->query();
        $plain = new Plain\Select();
        $plain->bare = $bare;
        $plain->differs = Repeat::differs($query);
        $plain->grouped = Walk::aggregates($query) || $q->groupedForParent;

        // 1. select
        if ($values !== null) {
            $plain->list = $values();
        } elseif (!$this->unwinding->lifting->onlyAsked($q)) {
            foreach ($query->getSelect() as $alias => $value) {
                if ($plain->grouped && !$q->groupedForParent && !$this->unwinding->lifting->isGrouped($q, $value->expression)) {
                    throw new PlacementException(PlacementError::UngroupedNextToAggregate, sprintf('Column "%s".', $alias));
                }

                $plain->list[$alias] = $this->unwinding->values->at($q, $value->expression);
            }
        }

        // 2. from: order, attach, ask for the keys
        foreach ($q->children as $child) {
            if ($child->joinType === JoinType::Correlate && $child->columns === [] && !$child->read && !$child->groupedForParent) {
                $child->inline = true; // only scalar values were taken from it: no join needed
            }
        }

        $children = $this->unwinding->attaching->order($q);
        $on = [];

        foreach ($children as $i => $child) {
            if ($i > 0) {
                $this->unwinding->attaching->classify($child);

                if ($child->onKeys !== []) {
                    if ($child->kind === PlacementKind::Lateral) {
                        throw new PlacementException(PlacementError::LiftThroughDistinctOrGroup, 'An aggregate of a subquery that is both joined on keys and read per row.');
                    }

                    $child->kind = PlacementKind::Decorrelated;
                    $child->keys = [...$child->keys, ...$child->onKeys];
                }

                $on[$i] = $this->on($q, $child);
            }
        }

        // 3. where / having
        // The ON of whatever stands first in FROM is a WHERE condition; the others stay in their JOIN.
        $conditions = isset($children[0]) && $children[0]->on !== null ? Walk::conjuncts($children[0]->on) : [];

        foreach ($query->getWhere() as $condition) {
            array_push($conditions, ...Walk::conjuncts($condition->expression));
        }

        array_push($conditions, ...($q->within === null ? [] : Walk::conjuncts($q->within)));

        $conditions = array_merge([], ...array_map(static fn (Expression $e): array => self::apart($e, $query), $conditions));
        $values = static fn (array $all): array => array_map(static fn ($v): Expression => $v->expression, $all);

        foreach ([...$conditions, ...$values($query->getGroupBy()), ...$values($query->getHaving())] as $expression) {
            if (Walk::windowsOf($expression, $query)) {
                throw new PlacementException(PlacementError::WindowInFilter, 'A window function of this query in its own WHERE, ON, GROUP BY or HAVING.');
            }
        }

        foreach ($conditions as $condition) {
            if (isset($q->consumed[(string) $condition->identity()])) {
                continue;
            }

            if (Walk::countsOf($condition, $query)) {
                $plain->having[] = $this->unwinding->values->at($q, $condition);
            } else {
                $plain->where[] = $this->unwinding->values->at($q, $condition);
            }
        }

        // 4. group by
        $plain->groupBy = $this->unwinding->values->all($q, $values($query->getGroupBy()));
        $grouping = $query->getGrouping();
        $plain->grouping = $grouping === null ? null : [$grouping[0], array_map(fn (array $set): array => $this->unwinding->values->all($q, $values($set)), $grouping[1])];

        if ($q->groupedForParent || $q->joinType === JoinType::Correlate && $q->kind === PlacementKind::Decorrelated) {
            $plain->keys = $this->unwinding->values->all($q, array_column($q->keys, 0));
        }

        // 5. having, order by
        array_push($plain->having, ...$this->unwinding->values->all($q, $values($query->getHaving())));
        // grouped by its keys, its rows have no order of their own
        $plain->orderBy = $this->unwinding->lifting->onlyAsked($q) ? [] : $this->unwinding->values->orders($q, $query->getOrderBy(), $grouping !== null);
        $plain->distinctOn = $this->unwinding->values->all($q, $values($query->getDistinctOn()));
        $plain->first = $query->getDistinctOn() === [] ? [] : $this->unwinding->values->orders($q, $query->orderOfFirst());
        [$plain->distinct, $plain->limit, $plain->offset, $plain->ties] = [$query->distinct, $query->limit, $query->offset, $query->ties];

        if ($query->ties && $query->getOrderBy() === []) {
            throw new LogicException('WITH TIES takes the rows equal to the last one by ORDER BY, and there is none.');
        }

        if ($query->getLock() !== null && !$bare) {
            [$mode, $wait, $of] = $query->getLock();
            $plain->lock = [$mode, $wait, array_map(function (Source $source) use ($q): Plain\Place {
                $node = $this->unwinding->tree->find($q, $source);

                return $node !== null && $node->parent === $q
                    ? $node->place
                    : throw new PlacementException(PlacementError::SourceNotInQuery, 'FOR … OF takes sources of the locking query\'s own from().');
            }, $of)];
        }

        // 6. subqueries: dependents first, so they can still ask their providers for values
        foreach (array_reverse($children, true) as $i => $child) {
            $source = $this->source($child);
            array_unshift($plain->from, new Plain\Join($child->place, $source, $child->joinType, $child->kind === PlacementKind::Lateral, $on[$i] ?? []));
        }

        // 7. what was asked of it is known now
        if (!$bare) {
            foreach ($q->columns as [$alias, $value]) {
                $plain->list[$alias] = $value;
            }
        }

        return $plain;
    }

    /** @return list<Plain\Value> what joins $child */
    private function on(Node $q, Node $child): array
    {
        $on = $child->on === null ? [] : [$this->unwinding->values->at($q, $child->on)];

        foreach ($child->kind === PlacementKind::Decorrelated ? $child->keys : [] as [$inner, $outer, $innerLeft]) {
            $key = $this->unwinding->lifting->ask($child, $inner);
            $other = $this->unwinding->values->at($q, $outer);
            $on[] = new Plain\Applied(new Equals($inner, $outer), $innerLeft ? [$key, $other] : [$other, $key]);
        }

        return $on;
    }

    private function source(Node $node): Table|View|Plain\Select|Plain\Union|Plain\With|Plain\Rows|Plain\Unnest|Plain\Series
    {
        $source = $node->source;

        return match (true) {
            $source instanceof Table, $source instanceof View => $source,
            $source instanceof \EugeneErg\Preparer\Source\Unnest => new Plain\Unnest(
                $source,
                $this->unwinding->values->all($node->parent ?? throw new LogicException('UNNEST at the root.'), $source->arrays),
            ),
            $source instanceof \EugeneErg\Preparer\Source\Series => new Plain\Series(
                $source,
                $this->unwinding->values->at($node->parent ?? throw new LogicException('A series at the root.'), $source->from),
                $this->unwinding->values->at($node->parent, $source->to),
            ),
            $source instanceof Changed => $this->unwinding->entries->changed($source),
            $source instanceof Recursive => $this->unwinding->entries->recursive($source),
            $source instanceof Values => new Plain\Rows(array_map(fn (array $row): array => array_map(fn (mixed $cell): Plain\Value => $this->cell($cell), array_values($row)), $source->rows), $source->columns, array_map(fn (string $column): ?Expression => $source->typical($column), $source->columns)),
            $source instanceof Union => $this->union($node, $source),
            $source instanceof Rows && $node->sharedWith !== null => $this->unwinding->entries->entry(
                spl_object_id($node->sharedWith),
                null,
                array_map('strval', array_keys($source->getSelect())),
                $node->sharedWith,
                $this->unwinding,
            ),
            $source instanceof Rows => $this->build($node),
            default => throw new LogicException('Unknown source ' . $source::class),
        };
    }

    /** INTERSECT / EXCEPT: every part selects the columns in the first part's order. */
    private function union(Node $node, Union $union): Plain\Union
    {
        $merged = $union->getOperator() === SetOperator::Union;
        $columns = $merged ? $node->unionColumns : array_fill_keys($union->getColumns(), SqlType::Unknown);
        $parts = [];

        foreach ($node->children as $part) {
            $parts[] = $this->build($part, function () use ($part, $columns): array {
                $select = $part->query()->getSelect();

                return array_filter(array_map(
                    fn (string $name): ?Plain\Value => isset($select[$name]) ? $this->unwinding->values->at($part, $select[$name]->expression) : null,
                    array_combine(array_keys($columns), array_map('strval', array_keys($columns))),
                ));
            });
        }

        return new Plain\Union($union->getOperator(), $union->distinct, $parts, $columns, $node->unionKey);
    }

    /** A cell of Values reads no source: the row has none. */
    private function cell(mixed $value): Plain\Value
    {
        // a date, an interval: a value of its type, as anywhere else
        $value = $value instanceof AbstractType ? $value->expression : new Literal($value);

        if (Walk::sources($value) !== []) {
            throw new PlacementException(PlacementError::SourceNotInQuery, 'A cell of Values reads no source: a constant, a parameter or a function of them.');
        }

        return $this->unwinding->values->at(new Node(new Rows(), null, null), $value);
    }

    /**
     * NOT (a OR COUNT(*) > 4) is NOT a AND NOT COUNT(*) > 4, with NULLs too: what counts nothing filters the rows before
     * they are grouped, as written with AND it does.
     *
     * @return list<Expression>
     */
    private static function apart(Expression $condition, Rows $query): array
    {
        if (!$condition instanceof Not || !Walk::countsOf($condition, $query)) {
            return [$condition];
        }

        $of = $condition->arguments->toArray()[0];

        return $of instanceof AnyOf
            ? array_merge([], ...array_map(static fn (Expression $e): array => self::apart(new Not($e), $query), $of->arguments->toArray()))
            : [$condition];
    }
}
