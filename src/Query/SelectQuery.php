<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Syntax\Embeddable;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\RowsType;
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

    /** @internal how its rows look: with arrays inside (docs/nested.md) */
    public Shape $shape;

    /**
     * @param array<string, AbstractType|array<array-key, mixed>>|Shape $values key => a value, or an array of them, to any depth:
     *        ['id' => $orders->id, 'user' => ['id' => $users->id, 'name' => $users->name]]
     */
    public function __construct(array|Shape $values, Source|Change|null $rows = null)
    {
        $this->shape = $values instanceof Shape ? $values : Shape::of($values);
        $values = $this->shape->values;
        $this->change = $rows instanceof Change ? $rows->returning($values, $this->shape) : null;

        $rows = $rows === null || $rows instanceof Rows ? $rows ?? new Rows() : (new Rows())->from($rows);
        // rows of this very list, read from a string, stay themselves: their columns point at them
        $this->query = $values !== [] && $rows->getSelect() === $values ? $rows : $rows->listed($values);
    }

    /** @internal of rows that have a list already: SQL read from a string */
    public static function of(Rows $listed, ?Shape $shape = null): self
    {
        return new self($shape ?? $listed->getSelect(), $listed);
    }

    /**
     * The same list, arrays inside it too, and one value more, of these rows: for who reads a query in portions.
     *
     *     $page = $query->also('key', $orders->id, (new Rows(limit: 100))->from($query->query->getListed())->orderBy($orders->id));
     */
    public function also(string $name, AbstractType $value, Rows $rows): self
    {
        return new self($this->shape->also($name, $value), $rows);
    }

    /** @internal what is run: itself, or the change it is of */
    public function statement(): self|Change
    {
        return $this->change ?? $this;
    }

    /** @internal itself, where a row is a row of a table: $where names the place */
    public function flat(string $where): self
    {
        if (!$this->shape->isFlat || array_filter($this->getSelect(), static fn (AbstractType $v): bool => $v instanceof RowsType) !== []) {
            throw new InvalidArgumentException(sprintf('The list of %s is of columns: arrays and lists of rows inside a row are for who reads the result (docs/nested.md).', $where));
        }

        return $this;
    }

    /** @return array<string, AbstractType> the columns the database gives => value */
    public function getSelect(): array
    {
        return $this->query->getSelect();
    }
}
