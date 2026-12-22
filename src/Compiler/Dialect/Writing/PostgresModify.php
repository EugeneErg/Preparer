<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect\Writing;

use EugeneErg\Preparer\Compiler\Plain\Place;
use EugeneErg\Preparer\Compiler\Plain\Value;
use EugeneErg\Preparer\Source\Table;

/** @internal */
final readonly class PostgresModify implements ModifyWriter
{
    public function insert(string $into, string $with, string $rows): string
    {
        return $with . $into . $rows;
    }

    public function assignments(array $set, Place $target, ?Value $where = null): array
    {
        return $set;
    }

    public function returning(array $items): string
    {
        return ' RETURNING ' . implode(', ', $items);
    }

    public function checkConflictKey(Table $into, array $key, array $inserted): void
    {
    }

    public function excluded(bool $values): string
    {
        return 'EXCLUDED.%s';
    }

    public function conflicting(string $rows, bool $values): string
    {
        return $rows;
    }

    public function onConflict(string $table, array $key, string $first, ?array $set, ?string $where): string
    {
        $on = ' ON CONFLICT' . ($key === [] ? '' : ' (' . implode(', ', $key) . ')');

        return $set === null ? $on . ' DO NOTHING' : $on . ' DO UPDATE SET '
            . implode(', ', array_map(static fn (string $column, string $value): string => $column . ' = ' . $value, array_keys($set), $set))
            . ($where === null ? '' : ' WHERE ' . $where);
    }
}
