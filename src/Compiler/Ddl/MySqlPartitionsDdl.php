<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use DateTimeInterface;
use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Range;
use EugeneErg\Preparer\Schema\ConstraintKind;
use EugeneErg\Preparer\Schema\Partition;
use EugeneErg\Preparer\Schema\Partitioning;
use EugeneErg\Preparer\Schema\PartitionKind;
use EugeneErg\Preparer\Source\Table;

/** @internal partitions are parts of the table's definition; a range knows its upper end only and begins where the one before ends */
final class MySqlPartitionsDdl extends PartitionsDdl
{
    protected function laid(CreateTable $statement, Partitioning $partitioning): array
    {
        $table = $statement->table;
        $statement->temporary && $this->text->need(DdlFeature::TemporaryPartitions);

        foreach ($table->getColumns() as $column) {
            $column->references === null || $this->text->need(DdlFeature::ForeignKeysOfPartitions);
        }

        foreach ($table->getConstraints() as $constraint) {
            $constraint->kind !== ConstraintKind::ForeignKey || $this->text->need(DdlFeature::ForeignKeysOfPartitions);
        }

        $quoted = $this->text->quote($partitioning->column);

        if ($partitioning->kind === PartitionKind::Hash) {
            return [" PARTITION BY KEY ($quoted) PARTITIONS $partitioning->count", []];
        }

        if ($table->getColumns()[$partitioning->column]->type->timeZone) {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('"%s": MySQL has no partitions by timestampTz(); by timestamp() or date() it has.', $partitioning->column));
        }

        $before = null;
        $parts = [];

        foreach ($partitioning->parts as $name => $part) {
            if ($part instanceof Range) {
                $lower = $part->lower === null ? null : $this->value($table, $partitioning->column, $part->lower);

                if ($before !== null && $before !== $lower) {
                    throw new PlacementException(PlacementError::FeatureNotSupported, sprintf(
                        'The partition "%s" begins with %s, and the one before it ends with %s: in MySQL a partition begins where the one before ends, so give them in order and without gaps.',
                        $name,
                        $lower ?? 'nothing',
                        $before,
                    ));
                }

                $before = $part->upper === null ? 'MAXVALUE' : $this->value($table, $partitioning->column, $part->upper);
            }

            $parts[] = $this->part($table, $partitioning->column, (string) $name, $part);
        }

        return [" PARTITION BY {$partitioning->kind->value} COLUMNS ($quoted) (" . implode(', ', $parts) . ')', []];
    }

    /** Rows before the first range: PostgreSQL has no place for them, MySQL would lay them in the first one. */
    public function item(Table $table): ?string
    {
        $partitioning = $table->getPartitioning();
        $first = $partitioning?->kind === PartitionKind::Range ? array_values($partitioning->parts)[0] : null;

        if ($partitioning === null || !$first instanceof Range || !$this->text->supports(DdlFeature::CheckConstraints)) {
            return null;
        }

        // of a table read from the database it is among its constraints
        $name = $table->getName() . '_' . $partitioning->column . '_partitions';

        foreach ($table->getConstraints() as $constraint) {
            if ($constraint->name === $name) {
                return null;
            }
        }

        $quoted = $this->text->quote($partitioning->column);
        $conditions = [
            ...(($table->getColumns()[$partitioning->column] ?? null)?->nullable === true ? ["$quoted IS NOT NULL"] : []),
            ...($first->lower === null ? [] : ["$quoted >= " . $this->value($table, $partitioning->column, $first->lower)]),
        ];

        return $conditions === [] ? null : 'CONSTRAINT ' . $this->text->quote($name) . ' CHECK (' . implode(' AND ', $conditions) . ')';
    }

    public function alter(AlterTable $statement): array
    {
        $table = $statement->table;
        $alter = 'ALTER TABLE ' . $this->text->name($table) . ' ';
        $made = [];

        foreach ($statement->partitions as $name => $part) {
            $quoted = $this->text->quote((string) $name);
            $out = $this->text->qualified($table->getSchema(), $table->getName() . '_' . $name);
            array_push($made, ...match ($part) {
                Partition::Drop => [$alter . 'DROP PARTITION ' . $quoted],
                // a table made as this one changes places with the partition, and that one goes, empty
                Partition::Detach => [
                    "CREATE TABLE $out LIKE " . $this->text->name($table),
                    "ALTER TABLE $out REMOVE PARTITIONING",
                    $alter . "EXCHANGE PARTITION $quoted WITH TABLE $out",
                    $alter . 'DROP PARTITION ' . $quoted,
                ],
                default => [$alter . 'ADD PARTITION (' . $this->part($statement->getKnown(), $statement->getKnown()->getPartitioning()->column ?? '', (string) $name, $part) . ')'],
            });
        }

        return $made;
    }

    /** @param Range|Partition|list<int|string|bool|DateTimeInterface|null> $part */
    private function part(Table $table, string $column, string $name, Range|Partition|array $part): string
    {
        return 'PARTITION ' . $this->text->quote($name) . ' VALUES ' . match (true) {
            $part instanceof Partition => $this->text->need(DdlFeature::DefaultPartition),
            $part instanceof Range => 'LESS THAN (' . ($part->upper === null ? 'MAXVALUE' : $this->value($table, $column, $part->upper)) . ')',
            default => 'IN (' . implode(', ', array_map(fn (int|string|bool|DateTimeInterface|null $v): string => $this->value($table, $column, $v), $part)) . ')',
        };
    }
}
