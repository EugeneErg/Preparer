<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use InvalidArgumentException;

/**
 * One recursive query, shared by every occurrence (copy) of a Recursive.
 *
 * @internal
 */
final class RecursiveDefinition
{
    /** The step; set once, right after the Recursive it reads exists. */
    public Rows $step;

    /** The column that says a row has been on the way already; null — cycles are not looked for. */
    public ?string $looped = null;

    /** @var array<string, TreeOrder> the columns to order by */
    public array $orders = [];

    /** @param list<string> $cycle a row with the same values here as one on the way to it is the last there */
    public function __construct(
        public readonly Rows $query,
        public readonly bool $distinct,
        public readonly ?string $name,
        public readonly array $cycle = [],
    ) {
        $this->looped = $cycle === [] ? null : $this->free('looped');
    }

    /** A name for a column of its own, beside the columns selected. */
    public function free(string $name): string
    {
        while (isset($this->query->getSelect()[$name]) || $name === $this->looped || isset($this->orders[$name])) {
            $name .= '_';
        }

        return $name;
    }

    /** @param list<string> $columns */
    public function check(array $columns): void
    {
        foreach ($columns as $column) {
            if (!isset($this->query->getSelect()[$column])) {
                throw new InvalidArgumentException(sprintf('The recursive query has no column "%s".', $column));
            }
        }
    }

    /** @param list<string> $by */
    public function ordered(bool $depthFirst, array $by, ?string $name = null): string
    {
        if ($by === []) {
            throw new InvalidArgumentException("Name the columns neighbours are ordered by: depthFirst('name').");
        }

        // the order is one more column, by which every row differs from the same one found by another way
        if ($this->distinct && $this->cycle === []) {
            throw new InvalidArgumentException('With an order UNION drops no row found again, and the query may never end: name the columns by which rows are the same, cycle: [\'id\'], CYCLE id SET looped USING path.');
        }

        $this->check($by);

        foreach ($name === null ? $this->orders : [] as $known => $order) {
            if ($order->depthFirst === $depthFirst && $order->by === $by) {
                return $known;
            }
        }

        $name ??= $this->free('ord' . (count($this->orders) + 1));
        $this->orders[$name] = new TreeOrder($depthFirst, $by);

        return $name;
    }
}
