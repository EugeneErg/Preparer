<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;

/**
 * INSERT INTO $into: one row of values, or one row per row of $source
 * (a table, a Values array, a union or a query) — like SELECT … FROM $source.
 * A query with its own select() and no set() is inserted as it is: its select aliases are the columns.
 */
final class InsertQuery implements Statement
{
    /** @var array<string, AbstractType> */
    private array $set = [];

    /** @var array<string, AbstractType> */
    private array $returning = [];

    public function __construct(
        public readonly Table $into,
        public readonly ?Source $source = null,
    ) {
    }

    /** @param array<string, AbstractType|int|float|string|bool|null> $values column => value */
    public function set(array $values): self
    {
        foreach ($values as $column => $value) {
            $this->set[(string) $column] = $value instanceof AbstractType ? $value : AbstractType::of(new Literal($value));
        }

        return $this;
    }

    /**
     * Columns of the inserted rows. PostgreSQL only.
     *
     * @param array<string, AbstractType> $values alias => a field of $into
     */
    public function returning(array $values): self
    {
        $this->returning = array_merge($this->returning, $values);

        return $this;
    }

    /** @return array<string, AbstractType> */
    public function getSet(): array
    {
        return $this->set;
    }

    /** @return array<string, AbstractType> */
    public function getReturning(): array
    {
        return $this->returning;
    }
}
