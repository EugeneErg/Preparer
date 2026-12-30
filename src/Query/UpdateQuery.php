<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use InvalidArgumentException;
use LogicException;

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

    /** Null — read from a string: it is said there what is changed. */
    private readonly ?Rows $of;

    /**
     * @param SelectQuery $values named as the columns, of rows with $target in their from()
     * @param RowsOfTable|null $rows @internal of SQL read from a string
     */
    public function __construct(Table $target, SelectQuery $values, ?RowsOfTable $rows = null)
    {
        parent::__construct($target, $rows ?? $values->query->getListed());
        $this->of = $rows === null ? clone $values->query->getListed() : null; // later changes of the rows are not in it
        $this->set = $values->flat('UPDATE')->getSelect() ?: throw new InvalidArgumentException('An update needs at least one column.');
    }

    /**
     * One more table of the same rows, changed by the same statement; every value is what it was before it:
     *
     *     $rows->update($orders, ['status' => 'paid'])->update($users, ['orders' => $users->orders->plus(1)]);
     *
     * @param array<string, AbstractType|int|float|string|bool|\DateTimeInterface|\BackedEnum|\DateInterval|\EugeneErg\Preparer\Range|\EugeneErg\Preparer\MultiRange|\EugeneErg\Preparer\Inet|\EugeneErg\Preparer\Geometry|\EugeneErg\Preparer\PlaneFigure|list<mixed>|null> $values column => value
     */
    #[\NoDiscard('update() changes nothing by itself: it returns the statement to run.')]
    public function update(Table $table, array $values): SeveralChanges
    {
        return new SeveralChanges($this, $this->beside($table, $values));
    }

    /**
     * @internal
     *
     * @param array<string, AbstractType|int|float|string|bool|\DateTimeInterface|\BackedEnum|\DateInterval|\EugeneErg\Preparer\Range|\EugeneErg\Preparer\MultiRange|\EugeneErg\Preparer\Inet|\EugeneErg\Preparer\Geometry|\EugeneErg\Preparer\PlaneFigure|list<mixed>|null> $values column => value
     */
    public function beside(Table $table, array $values): self
    {
        return new self($table, new SelectQuery(AbstractType::ofValues($values), $this->of ?? throw new LogicException('This update is read from a string: say the other table there, UPDATE a JOIN b ON … SET a.x = 1, b.y = 2.')));
    }

    /** @return non-empty-array<string, AbstractType> */
    public function getSet(): array
    {
        return $this->set;
    }
}
