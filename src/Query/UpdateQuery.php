<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use InvalidArgumentException;

/**
 * UPDATE: a table, and a list of its new values with the rows they are of:
 *
 *     $old = (new Rows())->from($orders)->where($orders->created_at->less($date));
 *     $db->execute($old->update($orders, ['archived' => true]));
 *     $db->execute(new UpdateQuery($orders, new SelectQuery(['archived' => Sql::value(true)], $old)));      // the same
 *     $db->execute(new UpdateQuery($orders, new SelectQuery(['archived' => Sql::value(false)], $orders)));  // all of the table
 *
 * A column in a value, $orders->total, is what it was before the change, whatever the order they are written in.
 */
final class UpdateQuery extends ModifyingQuery
{
    /** @var non-empty-array<string, AbstractType> */
    private readonly array $set;

    /**
     * @param SelectQuery $values named as the columns, of rows with $target in their from()
     * @param RowsOfTable|null $rows @internal of SQL read from a string
     */
    public function __construct(Table $target, SelectQuery $values, ?RowsOfTable $rows = null)
    {
        parent::__construct($target, $rows ?? $values->query->getListed());
        $this->set = $values->getSelect() ?: throw new InvalidArgumentException('An update needs at least one column.');
    }

    /** @return non-empty-array<string, AbstractType> */
    public function getSet(): array
    {
        return $this->set;
    }
}
