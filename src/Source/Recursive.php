<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use Closure;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Query\Selection;
use EugeneErg\Preparer\Syntax\Embeddable;
use EugeneErg\Preparer\Type\AbstractType;
use InvalidArgumentException;

/**
 * A recursive query: $anchor UNION [ALL] the step, which reads the rows found so far (docs/queries.md, §1).
 * Read like a table; WITH RECURSIVE is the compiler's business.
 *
 *     $tree = Recursive::of($roots, fn (Recursive $tree) => (new SelectQuery())
 *         ->from($children)->from($tree, $children->parent_id->equals($tree->id))
 *         ->select([...]));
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
     * @param Closure(self): Selection $step reads the rows found so far through the object it is given
     * @param bool $distinct UNION instead of UNION ALL: a row found again is dropped (stops cycles)
     * @param string|null $name the name in WITH; w1, w2… otherwise
     */
    public static function of(Selection $anchor, Closure $step, bool $distinct = false, ?string $name = null): self
    {
        $definition = new RecursiveDefinition($anchor->query, $distinct, $name);
        $self = new self($definition);
        $definition->step = $step($self)->query;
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
