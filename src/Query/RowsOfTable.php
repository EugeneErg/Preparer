<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Expression\Param;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Compiler\Placement\Walk;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\BooleanType;
use LogicException;

/**
 * The rows of a table that a query has, to be changed: what UpdateQuery and DeleteQuery take of them. Where a row
 * of the query is no one row of the table — of a group, of a pair counted off by a limit — it is refused, not guessed.
 *
 * @internal
 */
final readonly class RowsOfTable
{
    /**
     * @param list<Join> $joins the sources beside the table
     * @param list<BooleanType> $where
     * @param list<Order> $orderBy
     */
    private function __construct(public array $joins, public array $where, public array $orderBy, public int|Param|null $limit)
    {
    }

    /** @param bool $counted the limit is of rows of the table, whatever filters them: DELETE FROM t USING x … LIMIT 5 */
    public static function of(Rows $rows, Table $table, bool $counted = false): self
    {
        $refused = self::refused($rows, $table, $counted);

        if ($refused !== null) {
            throw new LogicException(sprintf('The rows of "%s" cannot be changed through this query: %s.', $table->getName(), $refused));
        }

        $joins = $where = [];

        foreach ($rows->getJoins() as $join) {
            if ($join->source !== $table) {
                $joins[] = $join;
            } elseif ($join->on !== null) {
                $where[] = new BooleanType($join->on);
            }
        }

        // the order says which are the first; of all of them it says nothing
        return new self($joins, [...$where, ...$rows->getWhere()], $rows->limit === null ? [] : $rows->getOrderBy(), $rows->limit);
    }

    private static function refused(Rows $rows, Table $table, bool $counted): ?string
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
            $rows->limit !== null && $beside !== [] && !$counted => 'its limit counts rows of the join, not of the table: ask of the others by correlate(), ->where($q->correlate($x, …)->exists())',
            $rows->getLock() !== null => 'a change locks its rows by itself, without lock()',
            $own[0]->type !== JoinType::Inner => 'the table is joined so that it may have no row there',
            default => null,
        };
    }
}
