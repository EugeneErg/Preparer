<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use DateTimeInterface;
use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Range;
use EugeneErg\Preparer\Schema\Partition;
use EugeneErg\Preparer\Schema\Partitioning;
use EugeneErg\Preparer\Schema\PartitionKind;
use EugeneErg\Preparer\Source\Table;

/** @internal each partition is a table, events_y2026 */
final class PostgresPartitionsDdl extends PartitionsDdl
{
    protected function laid(CreateTable $statement, Partitioning $partitioning): array
    {
        $table = $statement->table;
        $of = 'CREATE ' . ($statement->temporary ? 'TEMPORARY ' : '') . 'TABLE ' . ($statement->ifNotExists ? 'IF NOT EXISTS ' : '');
        $made = [];

        foreach ($partitioning->parts as $name => $part) {
            $made[] = $of . $this->part($table, (string) $name) . ' PARTITION OF ' . $this->text->name($table) . $this->holds($table, $partitioning->column, $part);
        }

        for ($i = 0; $i < $partitioning->count; ++$i) {
            $made[] = $of . $this->part($table, 'p' . $i) . ' PARTITION OF ' . $this->text->name($table) . " FOR VALUES WITH (MODULUS $partitioning->count, REMAINDER $i)";
        }

        return [' PARTITION BY ' . $partitioning->kind->value . ' (' . $this->text->quote($partitioning->column) . ')', $made];
    }

    public function alter(AlterTable $statement): array
    {
        $table = $statement->table;

        return array_map(fn (string $name, Range|Partition|array $part): string => match ($part) {
            Partition::Drop => 'DROP TABLE ' . $this->part($table, $name),
            Partition::Detach => 'ALTER TABLE ' . $this->text->name($table) . ' DETACH PARTITION ' . $this->part($table, $name),
            default => 'CREATE TABLE ' . $this->part($table, $name) . ' PARTITION OF ' . $this->text->name($table) . $this->holds($table, $statement->getKnown()->getPartitioning()->column ?? '', $part),
        }, array_map(strval(...), array_keys($statement->partitions)), array_values($statement->partitions));
    }

    /** @param Range|Partition|list<int|string|bool|DateTimeInterface|null> $part */
    private function holds(Table $table, string $column, Range|Partition|array $part): string
    {
        return match (true) {
            $part instanceof Partition => ' DEFAULT',
            $part instanceof Range => ' FOR VALUES FROM (' . ($part->lower === null ? 'MINVALUE' : $this->value($table, $column, $part->lower)) . ') TO (' . ($part->upper === null ? 'MAXVALUE' : $this->value($table, $column, $part->upper)) . ')',
            default => ' FOR VALUES IN (' . implode(', ', array_map(fn (int|string|bool|DateTimeInterface|null $v): string => $this->value($table, $column, $v), $part)) . ')',
        };
    }

    private function part(Table $table, string $name): string
    {
        return $this->text->qualified($table->getSchema(), $table->getName() . '_' . $name);
    }
}
