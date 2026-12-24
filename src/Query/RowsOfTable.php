<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Compiler\Placement\Walk;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use LogicException;

/**
 * The rows of a table that a query has, to be changed: what Rows::update() and delete() are made by. Where a row
 * of the query is no one row of the table — of a group, of a pair counted off by a limit — it is refused, not guessed.
 *
 * @internal
 */
final class RowsOfTable
{
    /**
     * @template T of ModifyingQuery
     * @param T $change of $table, with the limit of the query
     * @return T
     */
    public static function into(ModifyingQuery $change, Rows $rows, Table $table): ModifyingQuery
    {
        $refused = self::refused($rows, $table);

        if ($refused !== null) {
            throw new LogicException(sprintf('The rows of "%s" cannot be changed through this query: %s.', $table->getName(), $refused));
        }

        foreach ($rows->getJoins() as $join) {
            $on = $join->on === null ? null : new BooleanType($join->on);

            if ($join->source !== $table) {
                $change->from($join->source, $on, $join->type);
            } elseif ($on !== null) {
                $change->where($on);
            }
        }

        foreach ($rows->getWhere() as $condition) {
            $change->where($condition);
        }

        // which are the first; of all of them the order says nothing
        foreach ($rows->limit === null ? [] : $rows->getOrderBy() as $order) {
            $change->orderBy(AbstractType::of($order->value), $order->descending, $order->nulls);
        }

        return $change;
    }

    private static function refused(Rows $rows, Table $table): ?string
    {
        $own = array_values(array_filter($rows->getJoins(), static fn (Join $j): bool => $j->source === $table));
        $beside = array_filter($rows->getJoins(), static fn (Join $j): bool => $j->source !== $table && $j->type !== JoinType::Correlate);

        return match (true) {
            $rows->getOrigin() !== null => 'it is a copy, change the query itself',
            $own === [] => 'the table is not in its own from()',
            Walk::aggregates($rows), $rows->getHaving() !== [] => 'it is grouped, a row of it is of several rows of the table',
            $rows->distinct, $rows->getDistinctOn() !== [] => 'DISTINCT leaves one row of several',
            $rows->offset !== 0 => 'a change has no offset',
            $rows->ties => 'a change has no WITH TIES',
            $rows->limit !== null && $beside !== [] => 'its limit counts rows of the join, not of the table',
            $rows->getLock() !== null => 'a change locks its rows by itself, without lock()',
            $own[0]->type !== JoinType::Inner => 'the table is joined so that it may have no row there',
            default => null,
        };
    }
}
