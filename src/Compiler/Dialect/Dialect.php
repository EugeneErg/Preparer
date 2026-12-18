<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\DatePart;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\SqlType;

/**
 * What differs between SQL dialects. Placement (aliases, lifting, LATERAL, keys) does not depend on it;
 * a dialect only spells the result and says what it cannot do.
 */
interface Dialect
{
    public function quote(string $identifier): string;

    /** @param int $number 1-based, in text order */
    public function placeholder(int $number): string;

    public function castType(SqlType $type): string;

    public function supportsLateral(): bool;

    public function supportsJoin(JoinType $type): bool;

    public function divide(string $left, string $right): string;

    public function supportsReturning(): bool;

    /** Length in characters. */
    public function length(string $value): string;

    /**
     * NULL if any part is NULL.
     *
     * @param list<string> $parts
     */
    public function concat(array $parts): string;

    /** The part as an integer. */
    public function extract(DatePart $part, string $value): string;

    /** "DELETE FROM t AS a" in PostgreSQL, "DELETE a FROM t AS a" in MySQL. */
    public function deleteFrom(string $table, string $alias): string;

    /** " LIMIT …", " OFFSET …" or "" */
    public function limitOffset(?int $limit, int $offset): string;

    /**
     * A Values array as a derived table, without its alias.
     *
     * @param list<list<string>> $rows rendered cells; the first row's cells are already cast
     * @param list<string> $columns
     * @return array{string, string} [body, text after the alias: a column list or ""]
     */
    public function values(array $rows, array $columns): array;
}
