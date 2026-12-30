<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Old;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Type\AbstractType;

/**
 * INSERT, UPDATE or DELETE. The rows it changed are read as any others: a list is taken of them, or another query has them
 * in its from() — RETURNING, and WITH … AS (INSERT …) of SQL (docs/returning.md):
 *
 *     $new = (new Rows())->insert($orders, ['client' => 'Ann']);
 *     $db->fetchAll($new->select(['id' => $orders->id]));
 *     $db->execute((new Rows())->from($new)->from($items)->insert($lines, ['order_id' => $orders->id, 'name' => $items->name]));
 *
 * The change is made once, with the statement that reads it and in one step with it.
 */
abstract class Change implements Statement
{
    /** @var array<string, AbstractType> */
    private array $returning = [];

    /** @var array<string, string> what queries take of it: a column of a source => its name among the returned */
    private array $taken = [];

    private ?self $read = null;

    /** @internal how the rows it returns look (docs/nested.md) */
    public ?Shape $shape = null;

    /**
     * new SelectQuery($values, $this): what the rows are now, or were before a DELETE.
     *
     * @param array<string, AbstractType|array<array-key, mixed>> $values key => a value, or an array of them
     */
    #[\NoDiscard('select() changes nothing here: it returns the query to run.')]
    public function select(array $values): SelectQuery
    {
        return new SelectQuery($values, $this);
    }

    /**
     * @internal the sources whose columns may be read of its rows
     *
     * @return non-empty-list<Source>
     */
    abstract public function sources(): array;

    /**
     * @internal the same change that returns these values
     *
     * @param array<string, AbstractType> $values alias => value
     */
    public function returning(array $values, ?Shape $shape = null): static
    {
        $change = clone $this;
        [$change->returning, $change->taken, $change->read, $change->shape] = [$values, [], null, $shape];

        return $change;
    }

    /** @internal the same change as other queries read it: one for all of them, it returns what they take() */
    public function read(): static
    {
        /** @var static */
        return $this->read ??= $this->returning([]);
    }

    /** @internal the name among the returned of a column that a query reads */
    public function take(Field|Old $field): string
    {
        $of = $field->identity();
        $column = $field instanceof Old ? 'old_' . $field->column : $field->name;

        if (!isset($this->taken[$of])) {
            for ($name = $column, $i = 2; isset($this->returning[$name]); ++$i) {
                $name = $column . $i;
            }

            $this->returning[$name] = AbstractType::of($field);
            $this->taken[$of] = $name;
        }

        return $this->taken[$of];
    }

    /** @internal a query that only counts its rows takes no column, but reads them */
    public function takeAny(): void
    {
        if ($this->returning === []) {
            $this->returning = ['one' => AbstractType::of(new Literal(1))];
        }
    }

    /**
     * @internal
     *
     * @return array<string, AbstractType>
     */
    public function getReturning(): array
    {
        return $this->returning;
    }

    protected function __clone()
    {
        $this->read = null;
    }
}
