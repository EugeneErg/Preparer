<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Compiler\Placement\Walk;
use EugeneErg\Preparer\Enum\Overriding;
use EugeneErg\Preparer\Source\Changed;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use InvalidArgumentException;

/**
 * MERGE of the standard: the rows of $using brought into $into (docs/merge.md). At the end of a chain, $rows->merge():
 *
 *     $db->execute((new Rows())->from($delivery)->merge($stock, $delivery->id->equals($stock->id))
 *         ->whenMatchedDelete($delivery->gone->isTrue())
 *         ->whenMatchedUpdate(['amount' => $stock->amount->plus($delivery->amount)])
 *         ->whenNotMatchedInsert(['id' => $delivery->id, 'amount' => $delivery->amount])
 *         ->whenNotMatchedBySourceDelete());
 *
 * For each row the first clause whose condition holds is done, and no other. Each when…() returns another query.
 */
final class MergeQuery extends Change
{
    /** @var list<MergeClause> */
    private array $clauses = [];

    public readonly Source $using;

    public function __construct(public readonly Table $into, Source|Change $using, public readonly BooleanType $on)
    {
        $into->getSample() === null || throw new InvalidArgumentException('A sample is read, not changed: change the table where a row of the sample is, $sample->id->equals($table->id).');
        $this->using = $using instanceof Change ? new Changed($using->read()) : $using;

        if ($into === $using) {
            throw new InvalidArgumentException('A table is merged into itself through its copy(): (new Rows())->from($t->copy())->merge($t, …).');
        }
    }

    public function sources(): array
    {
        return [$this->into];
    }

    /** @param array<string, AbstractType|int|float|string|bool|\DateTimeInterface|\BackedEnum|\DateInterval|\EugeneErg\Preparer\Range|\EugeneErg\Preparer\MultiRange|\EugeneErg\Preparer\Inet|\EugeneErg\Preparer\Geometry|\EugeneErg\Preparer\PlaneFigure|list<mixed>|null> $set column => value */
    #[\NoDiscard('whenMatchedUpdate() changes nothing here: it returns another query.')]
    public function whenMatchedUpdate(array $set, ?BooleanType $when = null): self
    {
        return $this->update(MergeCase::Matched, $set, $when, 'whenMatchedNothing()');
    }

    #[\NoDiscard('whenMatchedDelete() changes nothing here: it returns another query.')]
    public function whenMatchedDelete(?BooleanType $when = null): self
    {
        return $this->clause(new MergeClause(MergeCase::Matched, $when, null));
    }

    /** The row is left as it is. */
    #[\NoDiscard('whenMatchedNothing() changes nothing here: it returns another query.')]
    public function whenMatchedNothing(?BooleanType $when = null): self
    {
        return $this->clause(new MergeClause(MergeCase::Matched, $when, null, true));
    }

    /**
     * @param array<string, AbstractType|int|float|string|bool|\DateTimeInterface|\BackedEnum|\DateInterval|\EugeneErg\Preparer\Range|\EugeneErg\Preparer\MultiRange|\EugeneErg\Preparer\Inet|\EugeneErg\Preparer\Geometry|\EugeneErg\Preparer\PlaneFigure|list<mixed>|null> $set column => value, of the source only; none — a row of defaults
     * @param Overriding|null $overriding whose number an identity column takes, as overriding() of an insert
     */
    #[\NoDiscard('whenNotMatchedInsert() changes nothing here: it returns another query.')]
    public function whenNotMatchedInsert(array $set, ?BooleanType $when = null, ?Overriding $overriding = null): self
    {
        return $this->clause(new MergeClause(MergeCase::NotMatched, $when, AbstractType::ofValues($set), overriding: $overriding));
    }

    /** The row of the source is passed by. */
    #[\NoDiscard('whenNotMatchedNothing() changes nothing here: it returns another query.')]
    public function whenNotMatchedNothing(?BooleanType $when = null): self
    {
        return $this->clause(new MergeClause(MergeCase::NotMatched, $when, null, true));
    }

    /**
     * A row of the table that the source has not: what is gone from a full list.
     *
     * @param array<string, AbstractType|int|float|string|bool|\DateTimeInterface|\BackedEnum|\DateInterval|\EugeneErg\Preparer\Range|\EugeneErg\Preparer\MultiRange|\EugeneErg\Preparer\Inet|\EugeneErg\Preparer\Geometry|\EugeneErg\Preparer\PlaneFigure|list<mixed>|null> $set column => value, of the table only
     */
    #[\NoDiscard('whenNotMatchedBySourceUpdate() changes nothing here: it returns another query.')]
    public function whenNotMatchedBySourceUpdate(array $set, ?BooleanType $when = null): self
    {
        return $this->update(MergeCase::NotMatchedBySource, $set, $when, 'whenNotMatchedBySourceNothing()');
    }

    /** A row of the table that the source has not is deleted: only when the source is a full list. */
    #[\NoDiscard('whenNotMatchedBySourceDelete() changes nothing here: it returns another query.')]
    public function whenNotMatchedBySourceDelete(?BooleanType $when = null): self
    {
        return $this->clause(new MergeClause(MergeCase::NotMatchedBySource, $when, null));
    }

    /** The row is left as it is. */
    #[\NoDiscard('whenNotMatchedBySourceNothing() changes nothing here: it returns another query.')]
    public function whenNotMatchedBySourceNothing(?BooleanType $when = null): self
    {
        return $this->clause(new MergeClause(MergeCase::NotMatchedBySource, $when, null, true));
    }

    /** @return list<MergeClause> */
    public function getClauses(): array
    {
        return $this->clauses;
    }

    /** @param array<string, mixed> $set */
    private function update(MergeCase $case, array $set, ?BooleanType $when, string $nothing): self
    {
        if ($set === []) {
            throw new InvalidArgumentException(sprintf('An update sets at least one column; to leave the row as it is — %s.', $nothing));
        }

        /** @var array<string, AbstractType|int|float|string|bool|\DateTimeInterface|\BackedEnum|\DateInterval|\EugeneErg\Preparer\Range|\EugeneErg\Preparer\MultiRange|\EugeneErg\Preparer\Inet|\EugeneErg\Preparer\Geometry|\EugeneErg\Preparer\PlaneFigure|list<mixed>|null> $set */
        return $this->clause(new MergeClause($case, $when, AbstractType::ofValues($set)));
    }

    private function clause(MergeClause $clause): self
    {
        foreach ($this->clauses as $before) {
            if ($before->case === $clause->case && $before->when === null) {
                throw new InvalidArgumentException(sprintf('WHEN %s without a condition takes every such row: nothing is left for the clause after it.', $clause->case->value));
            }
        }

        $absent = match ($clause->case) {
            MergeCase::Matched => [],
            MergeCase::NotMatched => [$this->into],
            MergeCase::NotMatchedBySource => Walk::subtreeSources($this->using),
        };

        foreach ($absent === [] ? [] : [...($clause->when === null ? [] : [$clause->when]), ...array_values($clause->set ?? [])] as $value) {
            foreach (Walk::sources($value->expression) as $source) {
                if (in_array($source, $absent, true)) {
                    throw new InvalidArgumentException($clause->case === MergeCase::NotMatched
                        ? sprintf('WHEN NOT MATCHED has no row of "%s": its values are of the source.', $this->into->getName())
                        : sprintf('WHEN NOT MATCHED BY SOURCE has no row of the source: its values are of "%s".', $this->into->getName()));
                }
            }
        }

        $merge = clone $this;
        $merge->clauses[] = $clause;

        return $merge;
    }
}
