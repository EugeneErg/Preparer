<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;

/**
 * UPDATE and DELETE: a target table, other sources and conditions (docs/placement.md, §8).
 *
 * Every target row is changed at most once. Ordinary sources (Inner) only filter the target rows;
 * a value from another source comes through Correlate: one value per target row.
 */
abstract class ModifyingQuery implements Statement
{
    /** @var list<Join> */
    private array $joins = [];

    /** @var list<BooleanType> */
    private array $where = [];

    /** @var array<string, AbstractType> */
    private array $returning = [];

    public function __construct(public readonly Table $target)
    {
    }

    public function from(Source $source, ?BooleanType $on = null, JoinType $joinType = JoinType::Inner): static
    {
        $this->joins[] = new Join($source, $joinType, $on?->expression);

        return $this;
    }

    public function where(BooleanType $condition): static
    {
        $this->where[] = $condition;

        return $this;
    }

    /**
     * PostgreSQL only.
     *
     * @param array<string, AbstractType> $values alias => value
     */
    public function returning(array $values): static
    {
        $this->returning = array_merge($this->returning, $values);

        return $this;
    }

    /** @return list<Join> */
    public function getJoins(): array
    {
        return $this->joins;
    }

    /** @return list<BooleanType> */
    public function getWhere(): array
    {
        return $this->where;
    }

    /** @return array<string, AbstractType> */
    public function getReturning(): array
    {
        return $this->returning;
    }
}
