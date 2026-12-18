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
        }

        foreach ([$query->getWhere(), $query->getHaving(), $query->getGroupBy(), $query->getSelect()] as $values) {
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
            return array_merge([], ...array_map(self::subtreeExpressions(...), $source->parts));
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
                $expression->value === null ? [] : self::sources($expression->value),
            ),
            $expression instanceof Exists => [$expression->query],
            $expression instanceof InQuery => [$expression->query, ...self::sources($expression->value)],
            $expression instanceof FunctionCall => array_merge(
                [],
                ...array_map(self::sources(...), $expression->arguments->toArray()),
            ),
            default => [],
        };
    }

    /** @return list<SelectQuery> subqueries that live inside the expression (EXISTS) */
    public static function subqueries(Expression $expression): array
    {
        return match (true) {
            $expression instanceof Exists => [$expression->query],
            $expression instanceof InQuery => [$expression->query, ...self::subqueries($expression->value)],
            $expression instanceof Aggregate && $expression->value !== null => self::subqueries($expression->value),
            $expression instanceof FunctionCall => array_merge(
                [],
                ...array_map(self::subqueries(...), $expression->arguments->toArray()),
            ),
            default => [],
        };
    }

    public static function countsOf(Expression $expression, SelectQuery $context): bool
    {
        return match (true) {
            $expression instanceof Aggregate => $expression->context === $context,
            $expression instanceof FunctionCall => $expression->arguments->any(
                static fn (Expression $a): bool => self::countsOf($a, $context),
            ),
            default => false,
        };
    }

    /** @return list<Expression> a AND b AND c → [a, b, c] */
    public static function conjuncts(Expression $expression): array
    {
        if (!$expression instanceof AllOf) {
            return [$expression];
        }

        return array_merge([], ...array_map(self::conjuncts(...), $expression->arguments->toArray()));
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
}
