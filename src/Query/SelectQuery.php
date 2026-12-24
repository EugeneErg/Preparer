<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Syntax\Embeddable;
use EugeneErg\Preparer\Type\AbstractType;
use InvalidArgumentException;

/**
 * SELECT: what is taken of some rows, and the rows. A statement to run, as InsertQuery, UpdateQuery and DeleteQuery are:
 *
 *     $big = (new Rows())->from($orders)->where($orders->total->greater(100));
 *     $db->fetchAll(new SelectQuery(['id' => $orders->id], $big));
 *     $db->fetchAll(new SelectQuery(['id' => $orders->id], $orders));      // of a whole table, a Union, Values
 *     $db->fetchAll(new SelectQuery(['now' => Sql::now()]));               // of nothing: one row
 *     $db->fetchAll(new SelectQuery(['id' => $orders->id], $insert));      // of what a change changed: its RETURNING
 *
 * It is not a source and not a value: other queries read the rows themselves, from($big) or correlate($big), and take
 * of them what they need. It is given where a whole query is wanted, by a View, an INSERT or an UPDATE, or where rows meet by
 * their columns: a part of a Union, the steps of a Recursive.
 */
final readonly class SelectQuery implements Statement
{
    use Embeddable;

    /** @internal the rows with their list */
    public Rows $query;

    /** @internal of the rows of a change alone: the change itself, returning the list */
    public ?Change $change;

    /** @param array<string, AbstractType> $values alias => value */
    public function __construct(array $values, Source|Change|null $rows = null)
    {
        $this->change = $rows instanceof Change ? $rows->returning($values) : null;

        foreach ($values as $name => $value) {
            // @phpstan-ignore instanceof.alwaysTrue (what a list is given without PHPStan)
            if (!$value instanceof AbstractType) {
                throw new InvalidArgumentException(sprintf('"%s" of the list is %s, not a value: a column, an aggregate, Sql::value(1).', $name, get_debug_type($value)));
            }
        }

        $rows = $rows === null || $rows instanceof Rows ? $rows ?? new Rows() : (new Rows())->from($rows);
        // rows of this very list, read from a string, stay themselves: their columns point at them
        $this->query = $values !== [] && $rows->getSelect() === $values ? $rows : $rows->listed($values);
    }

    /** @internal of rows that have a list already: SQL read from a string */
    public static function of(Rows $listed): self
    {
        return new self($listed->getSelect(), $listed);
    }

    /** @internal what is run: itself, or the change it is of */
    public function statement(): self|Change
    {
        return $this->change ?? $this;
    }

    /** @return array<string, AbstractType> alias => value */
    public function getSelect(): array
    {
        return $this->query->getSelect();
    }
}
