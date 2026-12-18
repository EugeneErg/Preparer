<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\DatePart;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;

final class PostgresDialect implements Dialect
{
    /** @param bool $questionMarks "?" instead of $1, $2…: PDO takes only "?" and numbers them itself */
    public function __construct(private readonly bool $questionMarks = false)
    {
    }

    public function quote(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    public function placeholder(int $number): string
    {
        return $this->questionMarks ? '?' : '$' . $number;
    }

    public function castType(SqlType $type): string
    {
        if ($type === SqlType::Unknown) {
            throw new PlacementException(PlacementError::TypeUnknown, 'A column of unknown type is cast.');
        }

        return match ($type) {
            SqlType::Integer => 'integer',
            SqlType::Numeric => 'numeric',
            SqlType::String => 'text',
            SqlType::Boolean => 'boolean',
            SqlType::DateTime => 'timestamp',
        };
    }

    public function supportsLateral(): bool
    {
        return true;
    }

    public function supportsJoin(JoinType $type): bool
    {
        return true;
    }

    public function divide(string $left, string $right): string
    {
        return "CAST($left AS numeric) / $right";
    }

    public function length(string $value): string
    {
        return "LENGTH($value)";
    }

    public function concat(array $parts): string
    {
        return implode(' || ', $parts);
    }

    /** EXTRACT gives numeric in PostgreSQL (seconds with fractions): the whole part, as in MySQL. */
    public function extract(DatePart $part, string $value): string
    {
        return "CAST(FLOOR(EXTRACT({$part->value} FROM $value)) AS integer)";
    }

    public function supportsReturning(): bool
    {
        return true;
    }

    public function deleteFrom(string $table, string $alias): string
    {
        return 'DELETE FROM ' . $table . ' AS ' . $alias;
    }

    public function limitOffset(?int $limit, int $offset): string
    {
        return ($limit === null ? '' : ' LIMIT ' . $limit) . ($offset === 0 ? '' : ' OFFSET ' . $offset);
    }

    public function values(array $rows, array $columns): array
    {
        return [
            '(VALUES ' . implode(', ', array_map(static fn (array $r): string => '(' . implode(', ', $r) . ')', $rows)) . ')',
            ' (' . implode(', ', array_map($this->quote(...), $columns)) . ')',
        ];
    }
}
