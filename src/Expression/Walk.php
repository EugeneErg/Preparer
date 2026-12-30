<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Expression\Aggregate\Aggregate;
use EugeneErg\Preparer\Expression\Function\AllOf;
use EugeneErg\Preparer\Source\ReadsBeside;
use EugeneErg\Preparer\Source\Rows;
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
    public static function ownExpressions(Rows $query): array
    {
        $result = [];

        foreach ($query->getJoins() as $join) {
            if ($join->on !== null) {
                $result[] = $join->on;
            }

            // the values UNNEST and a series read belong to the query that joins it
            if ($join->source instanceof ReadsBeside) {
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

        if (!$source instanceof Rows) {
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
            $source instanceof Rows => array_map(static fn ($j) => $j->source, $source->getJoins()),
            default => [],
        };

        foreach ($children as $child) {
            array_push($result, ...self::subtreeSources($child));
        }

        return $result;
    }

    /** @return list<Source> sources the expression reads: those of its fields, of its aggregates and windows, its queries */
    public static function sources(Expression $expression): array
    {
        return array_merge(
            match (true) {
                $expression instanceof Field => [$expression->source],
                $expression instanceof Aggregate => [$expression->context],
                $expression instanceof WindowFunction => [$expression->window->context],
                $expression instanceof OfQuery => [$expression->query()],
                default => [],
            },
            ...array_map(self::sources(...), self::parts($expression)),
        );
    }

    /** @return list<Expression> what the value is counted of, in the same query */
    public static function parts(Expression $expression): array
    {
        return $expression instanceof Composed ? $expression->parts() : [];
    }

    /** @param callable(Expression): bool $is */
    public static function anyPart(Expression $expression, callable $is): bool
    {
        foreach (self::parts($expression) as $part) {
            if ($is($part)) {
                return true;
            }
        }

        return false;
    }

    /** A window function of $context somewhere in the expression. */
    public static function windowsOf(Expression $expression, Rows $context): bool
    {
        return $expression instanceof WindowFunction && self::isOf($expression->window->context, $context)
            || self::anyPart($expression, static fn (Expression $e): bool => self::windowsOf($e, $context));
    }

    /** What points at $context is of $query: at it, or at the rows a list or a copy of it is of. */
    private static function isOf(Rows $context, Rows $query): bool
    {
        return $context === $query || $context === $query->rows();
    }

    /** @return list<Rows> the queries that live inside the expression */
    public static function subqueries(Expression $expression): array
    {
        return array_merge(
            $expression instanceof OfQuery ? [$expression->query()] : [],
            ...array_map(self::subqueries(...), self::parts($expression)),
        );
    }

    /** An aggregate of $context somewhere in the expression. */
    public static function countsOf(Expression $expression, Rows $context): bool
    {
        return $expression instanceof Aggregate
            ? self::isOf($expression->context, $context)
            : self::anyPart($expression, static fn (Expression $e): bool => self::countsOf($e, $context));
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
     * @return list<Rows>
     */
    public static function contexts(Expression $expression): array
    {
        return array_merge(
            $expression instanceof Aggregate ? [$expression->context] : [],
            ...array_map(self::contexts(...), self::parts($expression)),
        );
    }

    /** Its rows are not all the matching ones: an aggregate over them is one of a query around it. */
    public static function counted(Rows $query): bool
    {
        return ($query->limit !== null || $query->offset !== 0 || $query->distinct || $query->getDistinctOn() !== []) && !self::aggregates($query);
    }

    /** Uses an aggregate of itself, or groups: its rows collapse. */
    public static function aggregates(Rows $query): bool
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
        $found = array_merge(
            $expression instanceof Field && $expression->source === $source ? [$expression->name] : [],
            ...array_map(static fn (Expression $e): array => self::columnsOf($e, $source), self::parts($expression)),
        );

        foreach ($expression instanceof OfQuery ? self::subtreeExpressions($expression->query()) : [] as $inner) {
            array_push($found, ...self::columnsOf($inner, $source));
        }

        return array_values(array_unique($found));
    }

    /** @return list<Source> every source inside the query: its from() tree and the subqueries of its expressions */
    public static function allSources(Rows $query): array
    {
        $result = [];

        foreach (self::subtreeSources($query) as $source) {
            $result[spl_object_id($source)] = $source;

            if ($source instanceof Rows) {
                foreach (self::ownExpressions($source) as $expression) {
                    foreach (self::subqueries($expression) as $subquery) {
                        foreach (self::allSources($subquery) as $inner) {
                            $result[spl_object_id($inner)] = $inner; // not by value: two tables alike are two
                        }
                    }
                }
            }
        }

        return array_values($result);
    }
}
