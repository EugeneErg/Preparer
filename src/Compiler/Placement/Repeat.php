<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

use EugeneErg\Preparer\Expression\Function\UserCall;
use EugeneErg\Preparer\Compiler\Placement\Walk;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Expression\Aggregate\Aggregate;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\FunctionCall;
use EugeneErg\Preparer\Expression\Function\Drawn;
use EugeneErg\Preparer\Expression\InQuery;
use EugeneErg\Preparer\Expression\WindowFunction;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Recursive;
use EugeneErg\Preparer\Source\Table;

/**
 * Whether a query computed twice could give other rows.
 *
 * @internal
 */
final class Repeat
{
    /**
     * Two evaluations could give different rows: Sql::random(), limit/offset or an order-dependent window
     * without a full order (by a unique key of the only table), SKIP LOCKED, a sample of a table. Unsure counts as yes.
     *
     * @param array<int, true> $seen recursive queries being looked into
     */
    public static function differs(Rows $query, array $seen = []): bool
    {
        foreach (Walk::allSources($query) as $source) {
            if ($source instanceof Recursive) {
                $definition = $source->getDefinition();

                if (isset($seen[spl_object_id($definition)])) {
                    continue; // a recursive query reading itself
                }

                $seen[spl_object_id($definition)] = true;

                if (self::differs($definition->query, $seen) || self::differs($definition->step, $seen)) {
                    return true;
                }
            }

            if ($source instanceof Table && $source->getSample() !== null) {
                return true;
            }

            if (!$source instanceof Rows) {
                continue;
            }

            // with all that are equal to the last, the first rows are always the same
            if (($source->limit !== null && !$source->ties || $source->offset !== 0 || $source->getDistinctOn() !== [])
                && !self::fullOrder($source, array_map(static fn (Order $o): Expression => $o->value, $source->getOrderBy()))
            ) {
                return true;
            }

            if (($source->getLock()[1] ?? null) === LockWait::SkipLocked) {
                return true;
            }

            foreach (Walk::ownExpressions($source) as $expression) {
                if (self::volatile($expression)) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function volatile(Expression $expression): bool
    {
        if ($expression instanceof Drawn || $expression instanceof UserCall && $expression->function->volatile) {
            return true;
        }

        if ($expression instanceof WindowFunction) {
            $window = $expression->window;
            $byOrder = in_array($expression->name, ['ROW_NUMBER', 'NTILE', 'LAG', 'LEAD', 'FIRST_VALUE', 'LAST_VALUE', 'NTH_VALUE'], true)
                || $window->frame?->kind === \EugeneErg\Preparer\Query\Frame::ROWS;

            if ($byOrder && !self::fullOrder($window->context, [...$window->partition, ...array_map(static fn (Order $o): Expression => $o->value, $window->order)])) {
                return true;
            }

            return array_filter(Walk::windowParts($expression), static fn (Expression $e): bool => self::volatile($e)) !== [];
        }

        return match (true) {
            $expression instanceof FunctionCall => $expression->arguments->any(static fn (Expression $a): bool => self::volatile($a)),
            $expression instanceof Aggregate => $expression->value !== null && self::volatile($expression->value),
            $expression instanceof InQuery => self::volatile($expression->value),
            default => false,
        };
    }

    /** Another value each time it is computed, for one row too. */
    public static function random(Expression $expression): bool
    {
        return $expression instanceof Drawn || $expression instanceof UserCall && $expression->function->volatile
            || $expression instanceof FunctionCall && $expression->arguments->any(static fn (Expression $a): bool => self::random($a))
            || $expression instanceof Aggregate && $expression->value !== null && self::random($expression->value);
    }

    /** @param list<Expression> $order the rows of $query are fully ordered: the order holds a key of its only table */
    public static function fullOrder(Rows $query, array $order): bool
    {
        $joins = $query->getJoins();

        if (count($joins) !== 1 || !$joins[0]->source instanceof Table) {
            return false;
        }

        $table = $joins[0]->source;
        $names = [];

        foreach ($order as $expression) {
            if ($expression instanceof Field && $expression->source === $table) {
                $names[] = $expression->name;
            }
        }

        foreach ($table->getKeys() as $key) {
            if (array_diff($key, $names) === []) {
                return true;
            }
        }

        return false;
    }
}
