<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

use EugeneErg\Preparer\Expression\Aggregate\Aggregate;
use EugeneErg\Preparer\Expression\Exists;
use EugeneErg\Preparer\Expression\InQuery;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\AllOf;
use EugeneErg\Preparer\Expression\Function\FunctionCall;
use EugeneErg\Preparer\Expression\WindowFunction;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Union;

/**
 * Read-only walks over queries and expressions.
 *
 * @internal
 */
final class Walk
{
    /** @return list<Expression> the expressions written in this query itself (not in its subqueries) */
    public static function ownExpressions(SelectQuery $query): array
    {
        $result = [];

        foreach ($query->getJoins() as $join) {
            if ($join->on !== null) {
                $result[] = $join->on;
            }

            // the values UNNEST and a series read belong to the query that joins it
            if ($join->source instanceof \EugeneErg\Preparer\Source\ReadsBeside) {
                array_push($result, ...$join->source->reads());
            }
        }

        foreach ([$query->getWhere(), $query->getHaving(), $query->getGroupBy(), $query->getDistinctOn(), $query->getSelect()] as $values) {
            foreach ($values as $value) {
                $result[] = $value->expression;
            }
        }

        foreach ($query->getOrderBy() as $order) {
            $result[] = $order->value;
        }

        return $result;
    }

    /** @return list<Expression> the expressions of this query and of every query below it */
    public static function subtreeExpressions(Source $source): array
    {
        if ($source instanceof Union) {
            return array_merge([], ...array_map(static fn (Source $s): array => self::subtreeExpressions($s), $source->parts));
        }

        if (!$source instanceof SelectQuery) {
            return [];
        }

        $result = self::ownExpressions($source);

        foreach ($source->getJoins() as $join) {
            array_push($result, ...self::subtreeExpressions($join->source));
        }

        foreach (self::ownExpressions($source) as $expression) {
            foreach (self::subqueries($expression) as $subquery) {
                array_push($result, ...self::subtreeExpressions($subquery));
            }
        }

        return $result;
    }

    /** @return list<Source> the source and every source below it */
    public static function subtreeSources(Source $source): array
    {
        $result = [$source];
        $children = match (true) {
            $source instanceof Union => $source->parts,
            $source instanceof SelectQuery => array_map(static fn ($j) => $j->source, $source->getJoins()),
            default => [],
        };

        foreach ($children as $child) {
            array_push($result, ...self::subtreeSources($child));
        }

        return $result;
    }

    /** @return list<Source> sources the expression reads: fields' sources and aggregates' contexts */
    public static function sources(Expression $expression): array
    {
        return match (true) {
            $expression instanceof Field => [$expression->source],
            $expression instanceof Aggregate => array_merge(
                [$expression->context],
                ...array_map(static fn (Expression $e): array => self::sources($e), $expression->parts()),
            ),
            $expression instanceof Exists, $expression instanceof \EugeneErg\Preparer\Expression\ArrayQuery, $expression instanceof \EugeneErg\Preparer\Expression\ValueQuery => [$expression->query],
            $expression instanceof InQuery => [$expression->query, ...self::sources($expression->value)],
            $expression instanceof FunctionCall => array_merge(
                [],
                ...array_map(static fn (Expression $e): array => self::sources($e), $expression->arguments->toArray()),
            ),
            $expression instanceof WindowFunction => array_merge(
                [$expression->window->context],
                ...array_map(static fn (Expression $e): array => self::sources($e), self::windowParts($expression)),
            ),
            default => [],
        };
    }

    /** @return list<Expression> what a window function reads: its arguments, partition and order */
    public static function windowParts(WindowFunction $function): array
    {
        return [
            ...$function->arguments,
            ...($function->default === null ? [] : [$function->default]),
            ...($function->filter === null ? [] : [$function->filter]),
            ...$function->window->partition,
            ...array_map(static fn ($o): Expression => $o->value, $function->window->order),
        ];
    }

    /** A window function of $context somewhere in the expression. */
    public static function windowsOf(Expression $expression, SelectQuery $context): bool
    {
        return match (true) {
            $expression instanceof WindowFunction => self::isOf($expression->window->context, $context)
                || array_filter(self::windowParts($expression), static fn (Expression $e): bool => self::windowsOf($e, $context)) !== [],
            $expression instanceof FunctionCall => $expression->arguments->any(
                static fn (Expression $a): bool => self::windowsOf($a, $context),
            ),
            $expression instanceof Aggregate => array_filter($expression->parts(), static fn (Expression $e): bool => self::windowsOf($e, $context)) !== [],
            default => false,
        };
    }

    /** What points at $context is of $query: at it, or at the rows a list or a copy of it is of. */
    private static function isOf(SelectQuery $context, SelectQuery $query): bool
    {
        return $context === $query || $context === $query->rows();
    }

    /** @return list<SelectQuery> subqueries that live inside the expression (EXISTS) */
    public static function subqueries(Expression $expression): array
    {
        return match (true) {
            $expression instanceof Exists, $expression instanceof \EugeneErg\Preparer\Expression\ArrayQuery, $expression instanceof \EugeneErg\Preparer\Expression\ValueQuery => [$expression->query],
            $expression instanceof InQuery => [$expression->query, ...self::subqueries($expression->value)],
            $expression instanceof Aggregate => array_merge([], ...array_map(static fn (Expression $e): array => self::subqueries($e), $expression->parts())),
            $expression instanceof FunctionCall => array_merge(
                [],
                ...array_map(static fn (Expression $e): array => self::subqueries($e), $expression->arguments->toArray()),
            ),
            $expression instanceof WindowFunction => array_merge([], ...array_map(static fn (Expression $e): array => self::subqueries($e), self::windowParts($expression))),
            default => [],
        };
    }

    public static function countsOf(Expression $expression, SelectQuery $context): bool
    {
        return match (true) {
            $expression instanceof Aggregate => self::isOf($expression->context, $context),
            $expression instanceof FunctionCall => $expression->arguments->any(
                static fn (Expression $a): bool => self::countsOf($a, $context),
            ),
            $expression instanceof WindowFunction => array_filter(
                self::windowParts($expression),
                static fn (Expression $e): bool => self::countsOf($e, $context),
            ) !== [],
            default => false,
        };
    }

    /** @return list<Expression> a AND b AND c → [a, b, c] */
    public static function conjuncts(Expression $expression): array
    {
        if (!$expression instanceof AllOf) {
            return [$expression];
        }

        return array_merge([], ...array_map(static fn (Expression $e): array => self::conjuncts($e), $expression->arguments->toArray()));
    }

    /**
     * The queries whose aggregates the expression takes, itself or in its parts.
     *
     * @return list<SelectQuery>
     */
    public static function contexts(Expression $expression): array
    {
        $parts = match (true) {
            $expression instanceof Aggregate => $expression->parts(),
            $expression instanceof FunctionCall => $expression->arguments->toArray(),
            $expression instanceof WindowFunction => self::windowParts($expression),
            $expression instanceof InQuery => [$expression->value],
            default => [],
        };

        return array_merge($expression instanceof Aggregate ? [$expression->context] : [], ...array_map(static fn (Expression $e): array => self::contexts($e), $parts));
    }

    /** Its rows are not all the matching ones: an aggregate over them is one of a query around it. */
    public static function counted(SelectQuery $query): bool
    {
        return ($query->limit !== null || $query->offset !== 0 || $query->distinct || $query->getDistinctOn() !== []) && !self::aggregates($query);
    }

    /** Uses an aggregate of itself, or groups: its rows collapse. */
    public static function aggregates(SelectQuery $query): bool
    {
        if ($query->getGroupBy() !== []) {
            return true;
        }

        foreach (self::ownExpressions($query) as $expression) {
            if (self::countsOf($expression, $query)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string> names of the columns of $source the expression reads, also from inside its
     *     subqueries (a correlated one reads them too)
     */
    public static function columnsOf(Expression $expression, Source $source): array
    {
        $found = match (true) {
            $expression instanceof Field => $expression->source === $source ? [$expression->name] : [],
            $expression instanceof Aggregate => array_merge([], ...array_map(static fn (Expression $e): array => self::columnsOf($e, $source), $expression->parts())),
            $expression instanceof FunctionCall => array_merge([], ...array_map(
                static fn (Expression $a): array => self::columnsOf($a, $source),
                $expression->arguments->toArray(),
            )),
            $expression instanceof WindowFunction => array_merge([], ...array_map(
                static fn (Expression $a): array => self::columnsOf($a, $source),
                self::windowParts($expression),
            )),
            $expression instanceof InQuery => self::columnsOf($expression->value, $source),
            default => [],
        };

        foreach (self::subqueries($expression) as $subquery) {
            foreach (self::subtreeExpressions($subquery) as $inner) {
                array_push($found, ...self::columnsOf($inner, $source));
            }
        }

        return array_values(array_unique($found));
    }

    /** @return list<Source> every source inside the query: its from() tree and the subqueries of its expressions */
    public static function allSources(SelectQuery $query): array
    {
        $result = [];

        foreach (self::subtreeSources($query) as $source) {
            $result[] = $source;

            if ($source instanceof SelectQuery) {
                foreach (self::ownExpressions($source) as $expression) {
                    foreach (self::subqueries($expression) as $subquery) {
                        array_push($result, ...self::allSources($subquery));
                    }
                }
            }
        }

        return array_values(array_unique($result, SORT_REGULAR));
    }
}
