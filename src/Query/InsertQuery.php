<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Enum\Overriding;
use EugeneErg\Preparer\Expression\Excluded;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Source\Changed;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use InvalidArgumentException;

/**
 * INSERT INTO $into: one row of values, or one row per row of $source
 * (a table, a Values array, a union or a query) — like SELECT … FROM $source.
 * A SelectQuery is inserted as it is: its select aliases are the columns.
 */
final class InsertQuery implements Statement
{
    /** @var array<string, AbstractType> */
    private readonly array $set;

    /** @internal the rows inserted, a whole query with its list; null — one row of getSet() */
    public readonly Source|SelectQuery|null $source;

    /** @var array<string, AbstractType> */
    private array $returning = [];

    private ?OnConflict $onConflict = null;

    private ?Overriding $overriding = null;

    /**
     * @param array<string, AbstractType|int|float|string|bool|\DateTimeInterface|\DateInterval|\EugeneErg\Preparer\Range|\EugeneErg\Preparer\MultiRange|\EugeneErg\Preparer\Inet|\EugeneErg\Preparer\Geometry|\EugeneErg\Preparer\PlaneFigure|list<mixed>|null>|Source|SelectQuery $values column => value; or rows whose columns are named as those of the table
     * @param Source|null $rows of which the values are taken, a row inserted for each; without them, one row
     */
    public function __construct(public readonly Table $into, array|Source|SelectQuery $values, ?Source $rows = null)
    {
        if (!is_array($values)) {
            if ($rows !== null) {
                throw new InvalidArgumentException('What is inserted is said once: new InsertQuery($table, $rows), or its values and the rows they are of, new InsertQuery($table, [\'id\' => $rows->id], $rows).');
            }

            $this->set = [];
            $this->source = $values;

            return;
        }

        $this->set = AbstractType::ofValues($values);
        // rows of nothing are one row
        $this->source = $rows instanceof Rows && $rows->isNothing() ? null : $rows;

        if ($this->source !== null && $this->set === []) {
            throw new InvalidArgumentException('Which columns take what of the rows: new InsertQuery($table, [\'id\' => $rows->id], $rows).');
        }
    }

    /**
     * A row that breaks a unique key is skipped. With $columns — only a conflict on that key
     * (ON CONFLICT (…) DO NOTHING); without — on any unique key (docs/queries.md, §4).
     */
    public function onConflictDoNothing(string ...$columns): self
    {
        $this->onConflict = new OnConflict(array_values($columns));

        return $this;
    }

    /**
     * Upsert: a row that conflicts on the key $columns updates the existing row instead.
     * Values: the existing row's columns are fields of the table ($users->visits), the new row's are
     * excluded('visits'); all of them are read before any is changed, in both dialects.
     * $where: update only when it holds (otherwise the row is left as it is).
     *
     * @param non-empty-list<string> $columns
     * @param array<string, AbstractType|int|float|string|bool|\DateTimeInterface|\DateInterval|null> $set column => value
     */
    public function onConflictUpdate(array $columns, array $set, ?BooleanType $where = null): self
    {
        if ($set === []) {
            throw new InvalidArgumentException('An upsert needs at least one column to update.');
        }

        $this->onConflict = new OnConflict($columns, AbstractType::ofValues($set), $where);

        return $this;
    }

    /**
     * In onConflictUpdate(): the value the conflicting row would have been inserted with, for a column of
     * the table — excluded($users->visits) — of its type.
     *
     * @template T of AbstractType
     * @param T $column
     * @return T
     */
    public function excluded(AbstractType $column): AbstractType
    {
        $field = $column->expression;

        if (!$field instanceof Field || $field->source !== $this->into) {
            throw new InvalidArgumentException('excluded() takes a column of the table inserted into.');
        }

        return new ($column::class)(new Excluded($this->into, $field->name, $field->type));
    }

    /**
     * OVERRIDING SYSTEM VALUE: a number of ours in a column GENERATED ALWAYS AS IDENTITY; USER VALUE: the database's,
     * whatever is given. A column of identity() takes a given number as it is.
     */
    public function overriding(Overriding $whose): self
    {
        $this->overriding = $whose;

        return $this;
    }

    public function getOverriding(): ?Overriding
    {
        return $this->overriding;
    }

    public function getOnConflict(): ?OnConflict
    {
        return $this->onConflict;
    }

    /**
     * What the inserted rows are now; in MySQL by Connection only (docs/returning.md).
     *
     * @param array<string, AbstractType> $values alias => a value of $into
     */
    public function returning(array $values): self
    {
        $this->returning = array_merge($this->returning, $values);

        return $this;
    }

    /** The rows it returns, for another statement to read: its source (docs/returning.md). */
    public function rows(): Changed
    {
        return new Changed($this);
    }

    /** @return array<string, AbstractType> */
    public function getSet(): array
    {
        return $this->set;
    }

    /** @internal the same insert that returns nothing */
    public function withoutReturning(): self
    {
        $insert = clone $this;
        $insert->returning = [];

        return $insert;
    }

    /** @return array<string, AbstractType> */
    public function getReturning(): array
    {
        return $this->returning;
    }
}
