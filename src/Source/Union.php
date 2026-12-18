<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use EugeneErg\Preparer\Enum\SetOperator;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Syntax\Embeddable;
use EugeneErg\Preparer\Query\SelectQuery;
use InvalidArgumentException;

/**
 * A union of queries (Р5, Р6), or their intersection or difference (docs/queries.md, §2).
 *
 * A column of the whole union takes the value of each part that selects it and NULL elsewhere.
 * A column of one part (part(n)) is that part's value and NULL for rows of other parts.
 *
 * INTERSECT and EXCEPT compare whole rows, so every part selects the same columns (by name, in any
 * order), all of them are always compared, and there are no part columns.
 */
final class Union implements Source
{
    use HasFields;
    use Embeddable;

    /** @var list<SelectQuery> */
    public readonly array $parts;

    private SetOperator $operator = SetOperator::Union;

    public function __construct(public readonly bool $distinct, SelectQuery ...$parts)
    {
        if (count($parts) < 2) {
            throw new InvalidArgumentException('A union needs at least two parts.');
        }

        $this->parts = array_values($parts);
    }

    /** Rows found in every part. $distinct: INTERSECT, otherwise INTERSECT ALL (as many as the fewest part has). */
    public static function intersect(bool $distinct, SelectQuery ...$parts): self
    {
        return self::compared(SetOperator::Intersect, $distinct, ...$parts);
    }

    /** Rows of the first part found in none of the others. $distinct: EXCEPT, otherwise EXCEPT ALL. */
    public static function except(bool $distinct, SelectQuery ...$parts): self
    {
        return self::compared(SetOperator::Except, $distinct, ...$parts);
    }

    /** @internal another object for the same union: a handle of it inside a query copy */
    public function twin(): self
    {
        $twin = new self($this->distinct, ...$this->parts);
        $twin->operator = $this->operator;

        return $twin;
    }

    public function getOperator(): SetOperator
    {
        return $this->operator;
    }

    /** @return list<string> for INTERSECT / EXCEPT: the columns of every part, in the first part's order */
    public function getColumns(): array
    {
        return array_map('strval', array_keys($this->parts[0]->getSelect()));
    }

    /** @param int $number 1-based */
    public function part(int $number): UnionPart
    {
        if ($this->operator !== SetOperator::Union) {
            throw new InvalidArgumentException(sprintf('%s has no part columns: its rows are compared whole.', $this->operator->value));
        }

        if (!isset($this->parts[$number - 1])) {
            throw new InvalidArgumentException(sprintf('The union has no part %d.', $number));
        }

        return new UnionPart($this, $number);
    }

    protected function field(string $name, SqlType $type): Field
    {
        if ($this->operator !== SetOperator::Union && !in_array($name, $this->getColumns(), true)) {
            throw new InvalidArgumentException(sprintf('The parts of %s select no column "%s".', $this->operator->value, $name));
        }

        return new Field($this, $name, $type);
    }

    private static function compared(SetOperator $operator, bool $distinct, SelectQuery ...$parts): self
    {
        $union = new self($distinct, ...$parts);
        $union->operator = $operator;
        $columns = $union->getColumns();
        sort($columns);

        foreach ($union->parts as $i => $part) {
            $own = array_map('strval', array_keys($part->getSelect()));
            sort($own);

            if ($columns === [] || $own !== $columns) {
                throw new InvalidArgumentException(sprintf(
                    '%s compares whole rows: part %d selects %s, part 1 %s.',
                    $operator->value,
                    $i + 1,
                    implode(', ', $own) ?: 'nothing',
                    implode(', ', $columns) ?: 'nothing',
                ));
            }
        }

        return $union;
    }
}
