<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Compiler\Placement\Walk;
use EugeneErg\Preparer\Source\Changed;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use InvalidArgumentException;

/**
 * MERGE of the standard: the rows of $using brought into $into (docs/merge.md).
 *
 *     $db->execute((new MergeQuery($stock, $delivery, $delivery->id->equals($stock->id)))
 *         ->whenMatchedDelete($delivery->gone->isTrue())
 *         ->whenMatchedUpdate(['amount' => $stock->amount->plus($delivery->amount)])
 *         ->whenNotMatchedInsert(['id' => $delivery->id, 'amount' => $delivery->amount]));
 *
 * For each row the first clause whose condition holds is done, and no other.
 */
final class MergeQuery implements Statement
{
    /** @var list<MergeClause> */
    private array $clauses = [];

    public readonly Source $using;

    public function __construct(public readonly Table $into, Source|Change $using, public readonly BooleanType $on)
    {
        $into->getSample() === null || throw new InvalidArgumentException('A sample is read, not changed: change the table where a row of the sample is, $sample->id->equals($table->id).');
        $this->using = $using instanceof Change ? new Changed($using->read()) : $using;

        if ($into === $using) {
            throw new InvalidArgumentException('A table is merged into itself through its copy(): new MergeQuery($t, $t->copy(), …).');
        }
    }

    /** @param array<string, AbstractType|int|float|string|bool|\DateTimeInterface|\DateInterval|\EugeneErg\Preparer\Range|\EugeneErg\Preparer\MultiRange|\EugeneErg\Preparer\Inet|\EugeneErg\Preparer\Geometry|\EugeneErg\Preparer\PlaneFigure|list<mixed>|null> $set column => value */
    public function whenMatchedUpdate(array $set, ?BooleanType $when = null): self
    {
        if ($set === []) {
            throw new InvalidArgumentException('An update sets at least one column; to leave the row as it is — whenMatchedNothing().');
        }

        return $this->clause(new MergeClause(true, $when, self::values($set)));
    }

    public function whenMatchedDelete(?BooleanType $when = null): self
    {
        return $this->clause(new MergeClause(true, $when, null));
    }

    /** The row is left as it is. */
    public function whenMatchedNothing(?BooleanType $when = null): self
    {
        return $this->clause(new MergeClause(true, $when, null, true));
    }

    /** @param array<string, AbstractType|int|float|string|bool|\DateTimeInterface|\DateInterval|\EugeneErg\Preparer\Range|\EugeneErg\Preparer\MultiRange|\EugeneErg\Preparer\Inet|\EugeneErg\Preparer\Geometry|\EugeneErg\Preparer\PlaneFigure|list<mixed>|null> $set column => value, of the source only; none — a row of defaults */
    public function whenNotMatchedInsert(array $set, ?BooleanType $when = null): self
    {
        return $this->clause(new MergeClause(false, $when, self::values($set)));
    }

    /** The row of the source is passed by. */
    public function whenNotMatchedNothing(?BooleanType $when = null): self
    {
        return $this->clause(new MergeClause(false, $when, null, true));
    }

    /** @return list<MergeClause> */
    public function getClauses(): array
    {
        return $this->clauses;
    }

    private function clause(MergeClause $clause): self
    {
        foreach ($this->clauses as $before) {
            if ($before->matched === $clause->matched && $before->when === null) {
                throw new InvalidArgumentException(sprintf('WHEN %sMATCHED without a condition takes every such row: nothing is left for the clause after it.', $clause->matched ? '' : 'NOT '));
            }
        }

        if (!$clause->matched) {
            foreach ([...($clause->when === null ? [] : [$clause->when]), ...array_values($clause->set ?? [])] as $value) {
                if (in_array($this->into, Walk::sources($value->expression), true)) {
                    throw new InvalidArgumentException(sprintf('WHEN NOT MATCHED has no row of "%s": its values are of the source.', $this->into->getName()));
                }
            }
        }

        $this->clauses[] = $clause;

        return $this;
    }

    /**
     * @param array<string, mixed> $set
     *
     * @return array<string, AbstractType>
     */
    private static function values(array $set): array
    {
        $values = [];

        foreach ($set as $column => $value) {
            $values[(string) $column] = $value instanceof AbstractType ? $value : AbstractType::ofValue($value);
        }

        return $values;
    }
}
