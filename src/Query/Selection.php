<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Expression\ArrayQuery;
use EugeneErg\Preparer\Expression\ValueQuery;
use EugeneErg\Preparer\Syntax\Embeddable;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\ArrayType;
use InvalidArgumentException;

/**
 * SELECT … of the rows of a query: what is run. Made by select() of the query, which stays as it was:
 *
 *     $big = (new SelectQuery())->from($orders)->where($orders->total->greater(100));
 *     $db->fetchAll($big->select(['id' => $orders->id]));
 *
 * It is not a source: another query reads the rows themselves, from($big), and takes of them what it needs. A list is
 * inside only where columns are put side by side or are one value: a part of a Union, IN, a View, INSERT … SELECT.
 */
final readonly class Selection implements Statement
{
    use Embeddable;

    /** @internal by select() of a query */
    public function __construct(/** @internal the rows with their list */ public SelectQuery $query)
    {
    }

    /** @return array<string, AbstractType> alias => value */
    public function getSelect(): array
    {
        return $this->query->getSelect();
    }

    /**
     * (SELECT x …): this query as a value — the one column it selects, of its one row; NULL when there is no row,
     * the database's error when there are more. The rows of each row are asked shorter: correlate().
     */
    public function value(): AbstractType
    {
        return AbstractType::of(new ValueQuery($this->query));
    }

    /**
     * ARRAY(SELECT …) of the standard: the one value this query selects, of each of its rows, in its order;
     * an empty array when there are none. Like exists(), it may refer to the query that uses it.
     *
     * @return ArrayType<AbstractType>
     */
    public function array(): ArrayType
    {
        $values = array_values($this->getSelect());

        if (count($values) !== 1) {
            throw new InvalidArgumentException('ARRAY(SELECT …) selects one value.');
        }

        $rows = (new SelectQuery())->from($this->query);
        $order = array_map(
            static fn (Order $o): array => $o->nulls === null ? [AbstractType::of($o->value), $o->descending] : [AbstractType::of($o->value), $o->descending, $o->nulls],
            $this->query->getOrderBy(),
        );
        $array = $rows->arrayAgg($values[0], $order);

        return new ArrayType(new ArrayQuery($rows->listed(['a' => $array]), $array->elements()));
    }
}
