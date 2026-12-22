<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect\Writing;

use EugeneErg\Preparer\Compiler\Dialect\Dialect;
use EugeneErg\Preparer\Compiler\Placement\Walk;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\BooleanType;

/** @internal */
final readonly class MySqlModify implements ModifyWriter
{
    public function __construct(private Dialect $dialect)
    {
    }

    public function insert(string $into, string $with, string $rows): string
    {
        return $into . ' ' . $with . ltrim($rows);
    }

    /**
     * Assignments in an order where each value reads the columns before any is changed: MySQL assigns
     * left to right, and a value reading a column assigned before it would see the new value. A column
     * read by others goes after them; columns reading each other cannot be ordered (E15).
     *
     * @param array<string, \EugeneErg\Preparer\Type\AbstractType> $set
     * @return array<string, \EugeneErg\Preparer\Type\AbstractType>
     */
    public function assignments(array $set, Table $target, ?BooleanType $where = null): array
    {
        $columns = array_map('strval', array_keys($set));
        $common = $where === null ? [] : Walk::columnsOf($where->expression, $target);
        $before = []; // column => columns it must be assigned before

        foreach ($set as $column => $value) {
            foreach ([...Walk::columnsOf($value->expression, $target), ...$common] as $read) {
                if ($read !== (string) $column && isset($set[$read])) {
                    $before[(string) $column][$read] = true; // (string) $column reads $read: assign it first
                }
            }
        }

        $ordered = [];

        while (count($ordered) < count($columns)) {
            $next = null;

            foreach ($columns as $column) {
                if (isset($ordered[$column])) {
                    continue;
                }

                // $column may go now unless an unplaced column reads it
                foreach ($columns as $reader) {
                    if (!isset($ordered[$reader]) && $reader !== $column && isset($before[$reader][$column])) {
                        continue 2;
                    }
                }

                $next = $column;
                break;
            }

            if ($next === null) {
                throw new PlacementException(PlacementError::FeatureNotSupported, sprintf(
                    'MySQL assigns columns one by one, and %s read each other: there is no order in which each reads the old values.',
                    implode(', ', array_diff($columns, array_keys($ordered))),
                ));
            }

            $ordered[$next] = $set[$next];
        }

        return $ordered;
    }
    public function returning(array $items): string
    {
        throw new PlacementException(PlacementError::ReturningNotSupported, 'RETURNING.');
    }

    /**
     * MySQL: the unique keys a new row can break are exactly $key. A key cannot be broken when one of its
     * columns is generated (identity) and not inserted.
     *
     * @param list<string> $key
     * @param list<string> $inserted
     */
    public function checkConflictKey(Table $into, array $key, array $inserted): void
    {
        if ($key === []) {
            return;
        }

        if ($into->getColumns() === []) {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf(
                'MySQL reacts to a conflict on any unique key of "%s", and its keys are unknown: give the table its columns.',
                $into->getName(),
            ));
        }

        $keys = $into->getKeys();

        $possible = [];

        foreach ($keys as $columns) {
            foreach ($columns as $name) {
                if ($into->getColumns()[$name]->identity && !in_array($name, $inserted, true)) {
                    continue 2;
                }
            }

            sort($columns);
            $possible[implode(', ', $columns)] = true;
        }

        sort($key);

        if (array_keys($possible) !== [implode(', ', $key)]) {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf(
                'MySQL reacts to a conflict on any unique key; a new row of "%s" can break (%s), not only (%s).',
                $into->getName(),
                implode('), (', array_keys($possible)),
                implode(', ', $key),
            ));
        }
    }
    /** The row alias; VALUES(col) before 8.0.19, which has none. */
    public function excluded(bool $values): string
    {
        return $values && !$this->dialect->atLeast('8.0.19') ? 'VALUES(%s)' : $this->dialect->quote('excluded') . '.%s';
    }

    public function conflicting(string $rows, bool $values): string
    {
        $alias = ' AS ' . $this->dialect->quote('excluded');

        return match (true) {
            !$values => ' SELECT * FROM (' . ltrim($rows) . ')' . $alias,
            $this->dialect->atLeast('8.0.19') => $rows . $alias,
            default => $rows,
        };
    }

    public function onConflict(string $table, array $key, string $first, ?array $set, ?string $where): string
    {
        if ($set === null) {
            $column = $table . '.' . ($key[0] ?? $first);

            return ' ON DUPLICATE KEY UPDATE ' . $column . ' = ' . $column; // changes nothing
        }

        return ' ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(
            static fn (string $column, string $value): string => $column . ' = '
                . ($where === null ? $value : 'CASE WHEN ' . $where . ' THEN ' . $value . ' ELSE ' . $table . '.' . $column . ' END'),
            array_keys($set),
            $set,
        ));
    }
}
