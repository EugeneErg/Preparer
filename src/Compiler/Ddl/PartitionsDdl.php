<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Type\AbstractType;
use DateTimeInterface;
use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\ConstraintKind;
use EugeneErg\Preparer\Schema\Partitioning;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;

/**
 * Partitions of a table (docs/partitions.md).
 *
 * @internal
 */
abstract class PartitionsDdl
{
    public function __construct(protected readonly DdlText $text)
    {
    }

    /**
     * What makes the table one of partitions: a clause after its columns, and statements after it.
     *
     * @param list<Constraint> $constraints
     * @return array{string, list<string>}
     */
    public function create(CreateTable $statement, array $constraints): array
    {
        $table = $statement->table;
        $partitioning = $table->getPartitioning();

        if ($partitioning === null) {
            return ['', []];
        }

        $table->__get($partitioning->column); // it is there

        // both databases keep a key within each partition alone
        foreach ($constraints as $constraint) {
            if (in_array($constraint->kind, [ConstraintKind::PrimaryKey, ConstraintKind::Unique], true)) {
                $this->checkKey($partitioning, $constraint->nameIn($table->getName()), $constraint->columns);
            }
        }

        foreach ($table->getIndexes() as $name => $index) {
            $index = $index->of((string) $name, $table);
            $index->unique && $this->checkKey($partitioning, $index->name, array_values(array_filter(array_map(static fn (AbstractType|Order $p): string => $p instanceof AbstractType && $p->expression instanceof Field ? $p->expression->name : ($p instanceof Order && $p->value instanceof Field ? $p->value->name : ''), $index->parts))));
        }

        return $this->laid($statement, $partitioning);
    }

    /** @return array{string, list<string>} */
    abstract protected function laid(CreateTable $statement, Partitioning $partitioning): array;

    /** @return list<string> */
    abstract public function alter(AlterTable $statement): array;

    /** A clause among the columns of CREATE TABLE, or none. */
    public function item(Table $table): ?string
    {
        return null;
    }

    /** An end of a range or a value of a list. */
    protected function value(Table $table, string $column, int|string|bool|DateTimeInterface|null $value): string
    {
        $type = ($table->getColumns()[$column] ?? null)?->type;

        return $this->text->spelling->literal($value instanceof DateTimeInterface ? $value->format(match (true) {
            $type?->kind === TypeKind::Date => 'Y-m-d',
            $type?->timeZone === true => 'Y-m-d H:i:s.uP',
            // as people write it, and compare it: '2026-01-01'
            $value->format('His.u') === '000000.000000' => 'Y-m-d',
            $value->format('u') === '000000' => 'Y-m-d H:i:s',
            default => 'Y-m-d H:i:s.u',
        }) : $value);
    }

    /** @param list<string> $columns */
    private function checkKey(Partitioning $partitioning, string $name, array $columns): void
    {
        if (!in_array($partitioning->column, $columns, true)) {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf(
                'The key "%s" is without "%2$s", by which the table is in partitions: both databases keep a key inside a partition only. Add "%2$s" to it (docs/partitions.md).',
                $name,
                $partitioning->column,
            ));
        }
    }
}
