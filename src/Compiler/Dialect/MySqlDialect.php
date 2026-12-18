<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\DatePart;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;

/** MySQL 8.0. LATERAL needs 8.0.14, VALUES ROW(…) 8.0.19; below that VALUES becomes UNION ALL. */
final class MySqlDialect implements Dialect
{
    public function __construct(private readonly string $version = '8.0.19')
    {
    }

    public function quote(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    public function placeholder(int $number): string
    {
        return '?';
    }

    public function castType(SqlType $type): string
    {
        if ($type === SqlType::Unknown) {
            throw new PlacementException(PlacementError::TypeUnknown, 'A column of unknown type is cast.');
        }

        return match ($type) {
            SqlType::Integer, SqlType::Boolean => 'SIGNED',
            SqlType::Numeric => 'DECIMAL(65, 30)',
            SqlType::String => 'CHAR',
            SqlType::DateTime => 'DATETIME',
        };
    }

    public function supportsLateral(): bool
    {
        return version_compare($this->version, '8.0.14', '>=');
    }

    public function supportsJoin(JoinType $type): bool
    {
        return $type !== JoinType::Full;
    }

    public function divide(string $left, string $right): string
    {
        return "$left / $right";
    }

    /** LENGTH counts bytes in MySQL. */
    public function length(string $value): string
    {
        return "CHAR_LENGTH($value)";
    }

    /** CONCAT is NULL if any part is NULL in MySQL. */
    public function concat(array $parts): string
    {
        return 'CONCAT(' . implode(', ', $parts) . ')';
    }

    public function extract(DatePart $part, string $value): string
    {
        return "EXTRACT({$part->value} FROM $value)";
    }

    public function supportsReturning(): bool
    {
        return false;
    }

    public function deleteFrom(string $table, string $alias): string
    {
        return 'DELETE ' . $alias . ' FROM ' . $table . ' AS ' . $alias;
    }

    public function limitOffset(?int $limit, int $offset): string
    {
        if ($offset === 0) {
            return $limit === null ? '' : ' LIMIT ' . $limit;
        }

        // MySQL has no OFFSET without LIMIT; this is the documented "no limit" value.
        return ' LIMIT ' . ($limit ?? '18446744073709551615') . ' OFFSET ' . $offset;
    }

    public function values(array $rows, array $columns): array
    {
        if (version_compare($this->version, '8.0.19', '>=')) {
            return [
                '(VALUES ' . implode(', ', array_map(static fn (array $r): string => 'ROW(' . implode(', ', $r) . ')', $rows)) . ')',
                ' (' . implode(', ', array_map($this->quote(...), $columns)) . ')',
            ];
        }

        $selects = [];

        foreach ($rows as $i => $row) {
            $cells = $i === 0
                ? array_map(fn (string $cell, string $column): string => $cell . ' AS ' . $this->quote($column), $row, $columns)
                : $row;
            $selects[] = 'SELECT ' . implode(', ', $cells);
        }

        return ['(' . implode(' UNION ALL ', $selects) . ')', ''];
    }
}
