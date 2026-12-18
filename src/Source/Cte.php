<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use Closure;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Syntax\Embeddable;
use EugeneErg\Preparer\Type\AbstractType;
use InvalidArgumentException;

/**
 * A query named once in WITH and read like a table, as often as needed (docs/queries.md, §1).
 *
 *     $recent = Cte::of($query);                    // WITH "w1" AS (…)
 *     $q->from($recent)->from($recent->copy(), …);  // two occurrences of one WITH entry
 *
 *     $tree = Cte::recursive($roots, fn (Cte $tree) => (new SelectQuery())
 *         ->from($children)->from($tree, $children->parent_id->equals($tree->id))
 *         ->select([...]));                          // WITH RECURSIVE
 *
 * Its columns are the select list of the query (of the first part, for a recursive one), typed by it.
 * The body is a query of its own: it cannot refer to the query that reads it (E2), and values from
 * inside it are taken through its columns only.
 */
final class Cte implements Source
{
    use HasFields;
    use Embeddable;

    private function __construct(private readonly CteDefinition $definition)
    {
    }

    public static function of(SelectQuery|Union $query, ?string $name = null): self
    {
        return new self(new CteDefinition(self::asQuery($query), null, false, $name));
    }

    /**
     * WITH RECURSIVE: $anchor UNION [ALL] the step, which reads the rows found so far through the Cte
     * it is given. Both select the same columns; the step's are taken by name, in the anchor's order.
     *
     * @param Closure(self): SelectQuery $step
     * @param bool $distinct UNION instead of UNION ALL: a row found again is dropped (stops cycles)
     */
    public static function recursive(SelectQuery $anchor, Closure $step, bool $distinct = false, ?string $name = null): self
    {
        $definition = new CteDefinition($anchor, null, $distinct, $name);
        $self = new self($definition);
        $definition->step = $step($self);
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

    /** Another occurrence of the same WITH entry: for a second join of it, as Table::copy(). */
    public function copy(): self
    {
        return new self($this->definition);
    }

    /** @internal */
    public function getDefinition(): CteDefinition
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
            ?? throw new InvalidArgumentException(sprintf('The CTE has no column "%s".', $column));

        return $value->expression->sqlType();
    }

    private static function asQuery(SelectQuery|Union $query): SelectQuery
    {
        if ($query instanceof SelectQuery) {
            if ($query->getSelect() === []) {
                throw new InvalidArgumentException('A CTE needs a query with a select list: its columns.');
            }

            return $query;
        }

        $names = [];

        foreach ($query->parts as $part) {
            foreach ($part->getSelect() as $name => $value) {
                $names[(string) $name] ??= $value->expression->sqlType();
            }
        }

        $select = [];

        foreach ($names as $name => $type) {
            $select[$name] = AbstractType::of(new Field($query, $name, $type));
        }

        return (new SelectQuery())->from($query)->select($select);
    }
}
