<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use LogicException;

/**
 * UPDATE of several tables, or DELETE from several, as one statement:
 *
 *     $rows = (new Rows())->from($orders)->from($users, $users->id->equals($orders->user_id))->where($orders->id->equals(5));
 *     $db->execute($rows->update($orders, ['status' => 'paid'])->update($users, ['paid' => $users->paid->plus($orders->total)]));
 *     $db->execute($rows->delete($orders, $users));
 *
 * Of each table the rows that are in $rows are changed, each once. All of them are found and all the values are counted
 * before anything is changed: the order the tables are named in says nothing (docs/queries.md).
 */
final readonly class SeveralChanges implements Statement
{
    /** @var non-empty-list<ModifyingQuery> all of them UpdateQuery, or DeleteQuery */
    private array $changes;

    /** @internal UpdateQuery::update(), Rows::delete() */
    public function __construct(ModifyingQuery $first, ModifyingQuery ...$others)
    {
        $this->changes = [$first, ...array_values($others)];
        $seen = [];

        foreach ($this->changes as $change) {
            $table = $change->target;
            $name = $table->getSchema() . '.' . $table->getName();

            if (isset($seen[$name])) {
                throw new LogicException(sprintf('"%s" is changed twice in one statement: say all of it at once.', $table->getName()));
            }

            if ($change->limit !== null) {
                throw new LogicException('A change of several tables has no limit: which rows of the others go with the first ones, is not said.');
            }

            $seen[$name] = true;
        }
    }

    /**
     * One more table, of the same rows.
     *
     * @param array<string, AbstractType|int|float|string|bool|\DateTimeInterface|\BackedEnum|\DateInterval|\EugeneErg\Preparer\Range|\EugeneErg\Preparer\MultiRange|\EugeneErg\Preparer\Inet|\EugeneErg\Preparer\Geometry|\EugeneErg\Preparer\PlaneFigure|list<mixed>|null> $values column => value
     */
    #[\NoDiscard('update() changes nothing by itself: it returns the statement to run.')]
    public function update(Table $table, array $values): self
    {
        $first = $this->changes[0];

        return $first instanceof UpdateQuery
            ? new self(...$this->changes, ...[$first->beside($table, $values)])
            : throw new LogicException('A statement updates or deletes, not both: run two in a transaction.');
    }

    /**
     * @internal
     *
     * @return non-empty-list<ModifyingQuery>
     */
    public function changes(): array
    {
        return $this->changes;
    }
}
