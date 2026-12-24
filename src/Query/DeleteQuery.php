<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;

/**
 * DELETE: a table, and which rows of it.
 *
 *     $old = (new Rows())->from($orders)->where($orders->created_at->less($date));
 *     $db->fetchAll($old->select(['id' => $orders->id]));      // shows them
 *     $db->execute($old->delete($orders));                     // new DeleteQuery($orders, $old)
 *     $db->execute(new DeleteQuery($orders));                  // all of the table
 */
final class DeleteQuery extends ModifyingQuery
{
    /** @param Rows|RowsOfTable|null $rows with $target in their from(); RowsOfTable is of SQL read from a string */
    public function __construct(Table $target, Rows|RowsOfTable|null $rows = null)
    {
        parent::__construct($target, $rows);
    }
}
