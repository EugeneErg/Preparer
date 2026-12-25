<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Enum\Overriding;
use EugeneErg\Preparer\Expression\Excluded;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use InvalidArgumentException;

/**
 * INSERT INTO $into: one row of values, or one row per row of $source
 * (a table, a Values array, a union or a query) — like SELECT … FROM $source.
 * A SelectQuery is inserted as it is: its select aliases are the columns.
 */
final class InsertQuery extends Change
{
    /** @var array<string, AbstractType> */
    private readonly array $set;

    /** @internal the rows inserted; null — one row of getSet() */
    public readonly ?Source $source;

    private ?OnConflict $onConflict = null;

    private ?Overriding $overriding = null;

    /** @param SelectQuery|Source $values a list named as the columns, or rows whose columns are named so */
    public function __construct(public readonly Table $into, SelectQuery|Source $values)
    {
        $into->getSample() === null || throw new InvalidArgumentException('A sample is read, not changed: change the table where a row of the sample is, $sample->id->equals($table->id).');
        if ($values instanceof Source) {
            $this->set = [];
            $this->source = $values;

            return;
        }

        $rows = $values->query->getListed();
        $this->set = $values->getSelect();
        $only = $rows->only();
        // rows of nothing are one row; those of Values alone are written as they are
        $this->source = $rows->isNothing() ? null : ($only instanceof Values ? $only : $rows);

        if ($this->source !== null && $this->set === []) {
            throw new InvalidArgumentException('Which columns take what of the rows: $rows->insert($table, [\'id\' => $orders->id]).');
        }
    }

    public function sources(): array
    {
        return [$this->into];
    }

    /**
     * A row that breaks a unique key is skipped: that key, onConflictDoNothing(['email']), or, without it, any
     * (docs/queries.md, §4).
     *
     * @param list<string|AbstractType> $key as of onConflictUpdate()
     */
    #[\NoDiscard('onConflictDoNothing() changes nothing here: it returns another insert.')]
    public function onConflictDoNothing(array $key = [], ?BooleanType $among = null): self
    {
        if ($key === [] && $among !== null) {
            throw new InvalidArgumentException('Among which rows a key is unique is said with the key: onConflictDoNothing([\'email\'], among: …).');
        }

        $insert = clone $this;
        $insert->onConflict = new OnConflict($this->key($key), among: $among);

        return $insert;
    }

    /**
     * Upsert: a row that conflicts on the key updates the existing row instead. The key is said by what it is
     * unique by: columns, ['email'], or expressions, [$users->email->lower()].
     * Values: the existing row's columns are fields of the table ($users->visits), the new row's are
     * excluded('visits'); all of them are read before any is changed, in both dialects.
     * $where: update only when it holds (otherwise the row is left as it is).
     *
     * @param non-empty-list<string|AbstractType> $key
     * @param array<string, AbstractType|int|float|string|bool|\DateTimeInterface|\DateInterval|null> $set column => value
     * @param BooleanType|null $among where the unique index has a condition, the same one: among: $users->deleted_at->isNull()
     */
    #[\NoDiscard('onConflictUpdate() changes nothing here: it returns another insert.')]
    public function onConflictUpdate(array $key, array $set, ?BooleanType $where = null, ?BooleanType $among = null): self
    {
        if ($key === []) { // @phpstan-ignore identical.alwaysFalse (not everyone runs PHPStan)
            throw new InvalidArgumentException('An upsert needs its key: by which one the row is found, onConflictUpdate([\'email\'], […]).');
        }

        if ($set === []) {
            throw new InvalidArgumentException('An upsert needs at least one column to update.');
        }

        $insert = clone $this;
        $insert->onConflict = new OnConflict($this->key($key), AbstractType::ofValues($set), $where, $among);

        return $insert;
    }

    /**
     * @param array<string|AbstractType> $key
     *
     * @return list<string|AbstractType> a column by its name
     */
    private function key(array $key): array
    {
        return array_map(
            fn (string|AbstractType $k): string|AbstractType => !is_string($k) && $k->expression instanceof Field && $k->expression->source === $this->into ? $k->expression->name : $k,
            array_values($key),
        );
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
    #[\NoDiscard('overriding() changes nothing here: it returns another insert.')]
    public function overriding(Overriding $whose): self
    {
        $insert = clone $this;
        $insert->overriding = $whose;

        return $insert;
    }

    public function getOverriding(): ?Overriding
    {
        return $this->overriding;
    }

    public function getOnConflict(): ?OnConflict
    {
        return $this->onConflict;
    }

    /** @return array<string, AbstractType> */
    public function getSet(): array
    {
        return $this->set;
    }
}
