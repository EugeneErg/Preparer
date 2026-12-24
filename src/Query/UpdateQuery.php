<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use InvalidArgumentException;

/**
 * UPDATE: a table, its new values, and which rows of it.
 *
 *     $db->execute($old->update($orders, ['archived' => true]));                  // new UpdateQuery($orders, […], $old)
 *     $db->execute(new UpdateQuery($orders, ['archived' => false]));              // all of the table
 *
 * A column in a value, $orders->total, is what it was before the change, whatever the order they are written in.
 */
final class UpdateQuery extends ModifyingQuery
{
    /** @var non-empty-array<string, AbstractType> */
    private readonly array $set;

    /**
     * @param array<string, AbstractType|int|float|string|bool|\DateTimeInterface|\DateInterval|\EugeneErg\Preparer\Range|\EugeneErg\Preparer\MultiRange|\EugeneErg\Preparer\Inet|\EugeneErg\Preparer\Geometry|\EugeneErg\Preparer\PlaneFigure|list<mixed>|null> $values column => value
     * @param Rows|RowsOfTable|null $rows with $target in their from(); RowsOfTable is of SQL read from a string
     */
    public function __construct(Table $target, array $values, Rows|RowsOfTable|null $rows = null)
    {
        parent::__construct($target, $rows);
        $this->set = AbstractType::ofValues($values) ?: throw new InvalidArgumentException('An update needs at least one column.');
    }

    /** @return non-empty-array<string, AbstractType> */
    public function getSet(): array
    {
        return $this->set;
    }
}
