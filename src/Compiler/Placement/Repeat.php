<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

use EugeneErg\Preparer\Expression\Function\UserCall;
use EugeneErg\Preparer\Expression\Walk;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Expression\Aggregate\Aggregate;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\Drawn;
use EugeneErg\Preparer\Expression\WindowFunction;
use EugeneErg\Preparer\Query\Join;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Recursive;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;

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
        }

        return Walk::anyPart($expression, self::volatile(...));
    }

    /** Another value each time it is computed, for one row too. */
    public static function random(Expression $expression): bool
    {
        return $expression instanceof Drawn || $expression instanceof UserCall && $expression->function->volatile
            || Walk::anyPart($expression, self::random(...));
    }

    /**
     * The rows of $query are fully ordered: the order holds what its rows are grouped by, or a key of each of its tables.
     *
     * @param list<Expression> $order
     */
    public static function fullOrder(Rows $query, array $order): bool
    {
        if ($query->getGrouping() !== null) {
            return false;
        }

        if ($query->getGroupBy() !== []) {
            $ordered = array_map(static fn (Expression $e): string => (string) $e->identity(), $order);

            return array_filter($query->getGroupBy(), static fn (AbstractType $key): bool => !in_array((string) $key->expression->identity(), $ordered, true)) === [];
        }

        // of an outer join too: where one table has no row, those of the others are told apart by theirs
        $joins = array_filter($query->getJoins(), static fn (Join $j): bool => $j->type !== JoinType::Correlate);

        return $joins !== [] && array_filter($joins, static fn (Join $j): bool => !match (true) {
            $j->source instanceof Table => self::byKey($j->source, $order),
            $j->source instanceof Rows => self::fullOrder($j->source, $order),
            default => false,
        }) === [];
    }

    /** @param list<Expression> $order */
    private static function byKey(Table $table, array $order): bool
    {
        $names = [];
        $columns = $table->getColumns();

        foreach ($order as $expression) {
            // a unique column may hold many NULLs
            if ($expression instanceof Field && $expression->source === $table && isset($columns[$expression->name]) && (!$columns[$expression->name]->nullable || $columns[$expression->name]->primaryKey)) {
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
