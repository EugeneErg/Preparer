<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use Closure;
use EugeneErg\Preparer\Enum\Change;
use EugeneErg\Preparer\Routine\Row;
use EugeneErg\Preparer\Routine\TriggerBody;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use InvalidArgumentException;

/**
 * What the database does by itself with each row that is changed (docs/triggers.md):
 *
 *     new CreateTrigger('log', $orders, after: [Change::Update], when: fn ($new, $old) => $new->total->same($old->total)->not(), body: …)
 *
 * @template TColumns of array<string, Column<AbstractType>> = array<string, Column<AbstractType>>
 */
final readonly class CreateTrigger implements DdlStatement
{
    /**
     * @param string $name of this table: <table>_<name> in the database
     * @param Table<TColumns> $table
     * @param Closure(Row<TColumns>, Row<TColumns>, TriggerBody): mixed $body given the new row, the old one, and who writes
     * @param list<Change> $before the row may still be changed
     * @param list<Change> $after
     * @param (Closure(Row<TColumns>, Row<TColumns>): BooleanType)|null $when
     * @param list<string> $of of an UPDATE: only when it sets one of these columns, to the same value too. PostgreSQL's
     */
    public function __construct(
        public string $name,
        public Table $table,
        public Closure $body,
        public array $before = [],
        public array $after = [],
        public ?Closure $when = null,
        public array $of = [],
        public bool $orReplace = false,
    ) {
        if (($before === []) === ($after === [])) {
            throw new InvalidArgumentException('A trigger is run either before or after the change: after: [Change::Insert, Change::Update].');
        }

        if ($of !== [] && !in_array(Change::Update, $this->changes(), true)) {
            throw new InvalidArgumentException('of: is of an UPDATE, the columns it sets.');
        }

        foreach ($table->getColumns() === [] ? [] : $of as $column) {
            $table->__get($column); // told here when there is none
        }
    }

    /** @return non-empty-list<Change> */
    public function changes(): array
    {
        $changes = array_values(array_filter(Change::cases(), fn (Change $c): bool => in_array($c, [...$this->before, ...$this->after], true)));

        return $changes === [] ? throw new InvalidArgumentException('A trigger of nothing.') : $changes;
    }

    /**
     * @internal the same on another table
     * @param Table<TColumns> $table
     * @return self<TColumns>
     */
    public function on(Table $table): self
    {
        return new self($this->name, $table, $this->body, $this->before, $this->after, $this->when, $this->of);
    }
}
