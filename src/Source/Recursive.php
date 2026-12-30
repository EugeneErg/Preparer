<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use Closure;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Syntax\Embeddable;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use InvalidArgumentException;

/**
 * A recursive query: $anchor UNION [ALL] the step, which reads the rows found so far (docs/queries.md, §1).
 * Read like a table; WITH RECURSIVE is the compiler's business.
 *
 *     $tree = Recursive::of($roots, fn (Recursive $tree) => new SelectQuery([…], (new Rows())
 *         ->from($children)->from($tree, $children->parent_id->equals($tree->id))));
 *
 * Its columns are the anchor's select list, typed by it. The parts are queries of their own: they cannot
 * refer to the query that reads the result (E2), and values from inside them are taken through its columns.
 */
final class Recursive implements Source
{
    use HasFields;
    use Embeddable;

    private function __construct(
        private readonly RecursiveDefinition $definition,
        /** A copy() that is computed on its own where the result could differ. */
        private readonly bool $separate = false,
    ) {
    }

    /**
     * Both parts select the same columns; the step's are taken by name, in the anchor's order.
     *
     * @param Closure(self): SelectQuery $step reads the rows found so far through the object it is given
     * @param bool $distinct UNION instead of UNION ALL: a row found again is dropped (stops cycles)
     * @param string|null $name the name in WITH; w1, w2… otherwise
     * @param list<string> $cycle what a row is known by, ['id']: one that has been on the way to itself is taken once
     *     more, marked looped(), and nothing is looked for after it
     */
    public static function of(SelectQuery $anchor, Closure $step, bool $distinct = false, ?string $name = null, array $cycle = []): self
    {
        $definition = new RecursiveDefinition($anchor->flat('a recursive query')->query, $distinct, $name, $cycle);
        $definition->check($cycle);
        $self = new self($definition);
        $definition->step = $step($self)->flat('a recursive query')->query;
        $columns = array_keys($anchor->getSelect());
        $stepColumns = array_keys($definition->step->getSelect());
        sort($columns);
        sort($stepColumns);

        if ($columns === [] || $columns !== $stepColumns) {
            throw new InvalidArgumentException(sprintf(
                'The recursive step selects %s, the anchor %s: both need the same columns.',
                implode(', ', $stepColumns) ?: 'nothing',
                implode(', ', $columns) ?: 'nothing',
            ));
        }

        return $self;
    }

    /**
     * The same recursive query, evaluated once more (docs/queries.md, §1): one WITH entry while it gives
     * the same rows each time, an entry of its own when it has randomness.
     */
    public function copy(): self
    {
        return new self($this->definition, true);
    }

    /** The very rows of this recursive query, read once more: the same WITH entry. */
    public function reuse(): self
    {
        return new self($this->definition);
    }

    /**
     * TRUE in a row that has been on the way to itself: the tree goes in a circle there. It is of cycle: […].
     *
     *     $rows->from($tree)->where($tree->looped()->not());   // each row of a way once
     */
    public function looped(): BooleanType
    {
        return new BooleanType(new Field($this, $this->definition->looped ?? throw new InvalidArgumentException(
            "Cycles are not looked for: say what a row is known by, Recursive::of(…, cycle: ['id']).",
        ), SqlType::Boolean));
    }

    /**
     * To order by: branch after branch, a row and then all that is under it, neighbours by these columns. Rows equal by
     * them have what is under them mixed: name one more column, depthFirst('name', 'id').
     */
    public function depthFirst(string ...$by): AbstractType
    {
        return $this->ordered(true, array_values($by));
    }

    /** To order by: level after level, neighbours by these columns. */
    public function breadthFirst(string ...$by): AbstractType
    {
        return $this->ordered(false, array_values($by));
    }

    /** @param list<string> $by */
    private function ordered(bool $depthFirst, array $by): AbstractType
    {
        return AbstractType::of(new Field($this, $this->definition->ordered($depthFirst, $by), SqlType::Unknown));
    }

    /**
     * A column by its name in a string: those of CYCLE and SEARCH too.
     *
     * @internal
     */
    public function named(string $column): AbstractType
    {
        return match (true) {
            $column === $this->definition->looped => $this->looped(),
            isset($this->definition->orders[$column]) => AbstractType::of(new Field($this, $column, SqlType::Unknown)),
            default => $this->__get($column),
        };
    }

    /**
     * @internal
     *
     * @return list<string> what named() takes
     */
    public function names(): array
    {
        return array_map('strval', [
            ...array_keys($this->definition->query->getSelect()),
            ...$this->definition->looped === null ? [] : [$this->definition->looped],
            ...array_keys($this->definition->orders),
        ]);
    }

    /** @internal */
    public function isSeparate(): bool
    {
        return $this->separate;
    }

    /** @internal */
    public function getDefinition(): RecursiveDefinition
    {
        return $this->definition;
    }

    public function __get(string $column): AbstractType
    {
        return AbstractType::of($this->field($column, $this->typeOf($column)));
    }

    public function __isset(string $column): bool
    {
        return isset($this->definition->query->getSelect()[$column]);
    }

    protected function field(string $name, SqlType $type): Field
    {
        $this->typeOf($name);

        return new Field($this, $name, $type);
    }

    private function typeOf(string $column): SqlType
    {
        $value = $this->definition->query->getSelect()[$column]
            ?? throw new InvalidArgumentException(sprintf('The recursive query has no column "%s".', $column));

        return $value->expression->sqlType();
    }
}
