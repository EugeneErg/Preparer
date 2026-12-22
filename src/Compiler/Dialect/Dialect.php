<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\DatePart;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Enum\SetOperator;
use EugeneErg\Preparer\Enum\SqlType;

/**
 * What differs between SQL dialects. Placement (aliases, lifting, LATERAL, keys) does not depend on it;
 * a dialect only spells the result and says what it cannot do.
 */
interface Dialect extends SchemaReading
{
    /** The words of a boolean, as PostgreSQL reads them. */
    public const TRUE_WORDS = "'t', 'tr', 'tru', 'true', 'y', 'ye', 'yes', 'on', '1'";

    public const FALSE_WORDS = "'f', 'fa', 'fal', 'fals', 'false', 'n', 'no', 'of', 'off', '0'";

    /** A date as the standard writes it, with a time or without: what text is made a date. */
    public const DATE_TEXT = '^[[:space:]]*[0-9]{4}-[0-9]{2}-[0-9]{2}([ T][0-9]{2}:[0-9]{2}(:[0-9]{2}([.][0-9]{1,6})?)?)?[[:space:]]*$';

    /** A number written in a JSON string, as JSON_VALUE takes it (no backslashes: MySQL's literals would eat them). */
    public const JSON_NUMBER = '^[[:space:]]*[+-]?([0-9]+[.]?[0-9]*|[.][0-9]+)([eE][+-]?[0-9]+)?[[:space:]]*$';

    /** 'postgres' or 'mysql': for statements whose whole shape differs (users and rights). */
    public function family(): string;

    public function atLeast(string $version): bool;

    public function quote(string $identifier): string;

    /** @param int $number 1-based, in text order */
    public function placeholder(int $number): string;

    public function castType(SqlType $type): string;

    /** (a, b) > (x, y) is read by an index on (a, b). */
    public function ordersRows(): bool;

    /**
     * A number given by PHP where nothing around says its type: next to such numbers only (1 + 1, 9 < 10), or a fraction
     * next to anything (total > 5.5, GREATEST(total, 7.5)). $value: what it is, null for one bound later.
     */
    public function constant(string $sql, SqlType $type, int|float|string|null $value): string;

    /** A fraction comes as text, and next to it numbers are compared as texts or counted as floats, whatever the column. */
    public function fractionsAreText(): bool;

    /**
     * UNNEST(a, b, …) WITH ORDINALITY AS alias(values…, ordinality): a FROM item reading the arrays of the
     * items before it.
     *
     * @param list<string> $arrays
     * @param list<\EugeneErg\Preparer\Expression\ArrayOf> $of
     * @param list<string> $values the value columns, quoted
     */
    public function unnest(array $arrays, array $of, string $alias, array $values, string $ordinality): string;

    /**
     * What an array is sorted by: element by element, a NULL element greater than any value, equal up to
     * the shorter — the shorter first (docs/arrays.md).
     */
    public function arraySort(string $array, \EugeneErg\Preparer\Expression\ArrayOf $of): string;

    /** What a range sorts by: PostgreSQL's order of ranges (docs/ranges.md). */
    public function rangeSort(string $range, \EugeneErg\Preparer\Expression\RangeOf $of): string;

    /**
     * The types of the database a column needs: made before it, dropped after it — PostgreSQL's enum
     * (docs/ddl.md, Т1); none elsewhere.
     *
     * @return array{create: list<string>, drop: list<string>}
     */
    public function columnTypes(\EugeneErg\Preparer\Schema\ColumnType $type): array;

    /**
     * A column moved to its enum of other values: statements to run before the ALTER TABLE of its other changes.
     *
     * @return list<string>
     */
    public function retypeEnum(string $table, string $column, \EugeneErg\Preparer\Schema\ColumnType $type): array;

    /**
     * An array of enums as the positions of its elements in the list (NULL stays NULL): an array of integers,
     * sorted as an enum sorts (docs/arrays.md).
     *
     * @param list<string> $values
     */
    public function enumPositions(string $array, array $values): string;

    /** What a set sorts by: its bits as an unsigned number, as MySQL sorts a SET (docs/set.md). */
    public function setSort(string $set): string;

    /** What an address sorts by, as PostgreSQL sorts inet (MySqlInet). */
    public function inetSort(string $inet): string;

    /** RANGE_AGG of $value (ranges or multiranges, $of): a multirange; $filter where the dialect has no FILTER. */
    public function rangeAgg(string $value, \EugeneErg\Preparer\Expression\RangeOf $of, ?string $filter): string;

    /** UNNEST(m) WITH ORDINALITY AS $alias($value, $ordinality) of a multirange: its ranges, in order. */
    public function unnestRanges(string $multirange, string $alias, string $value, string $ordinality): string;

    /** A subquery of EXISTS or IN, as the dialect has to have it. */
    public function semijoin(string $query): string;

    /** The type an array of these elements is cast to in queries (docs/arrays.md). */
    public function arrayType(\EugeneErg\Preparer\Expression\ArrayOf $of): string;

    /**
     * ARRAY[a, b, …] of these elements, written.
     *
     * @param list<string> $elements
     */
    public function arrayValue(array $elements, \EugeneErg\Preparer\Expression\ArrayOf $of): string;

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

    // ---- DDL (docs/ddl.md): spelled here; what a dialect cannot do even by emulation it refuses (E15)

    /**
     * A JSON text known when the query is built, $value its SQL: cast to JSON that keeps its numbers
     * as written, where the database would round them (MySQL: docs/functions.md, JSON numbers).
     */
    public function exactJson(string $value, string $text): string;

    /** A value written into the text: DDL takes no parameters. Strings quoted and escaped for this dialect. */
    public function literal(int|float|string|bool|null $value): string;

    public function columnType(\EugeneErg\Preparer\Schema\ColumnType $type): string;

    /** GENERATED BY DEFAULT AS IDENTITY / AUTO_INCREMENT */
    /**
     * The condition that keeps a column inside its type where this dialect's type is wider (an integer of 1
     * byte in a smallint): written as CONSTRAINT <table>_<column>_type, and read back into the type.
     */
    public function typeCheck(\EugeneErg\Preparer\Schema\ColumnType $type, string $column): ?string;

    /**
     * The value an enum sorts by: its position in $values where the type is not sorted so already.
     *
     * @param list<string> $values
     */
    public function enumSort(string $value, array $values): string;

    /** A column read where this dialect keeps it in another form: bit(n) as a number, money as numeric. */
    public function readColumn(\EugeneErg\Preparer\Schema\ColumnType $type, string $sql): string;

    /** A value written into such a column: a number into bit(n), a MAC address in one spelling. */
    public function writeColumn(\EugeneErg\Preparer\Schema\ColumnType $type, string $sql): string;

    public function identityClause(): string;

    /** "DEFAULT …" for a column of this type. */
    public function defaultClause(string $value, bool $isLiteral, bool $isNow, \EugeneErg\Preparer\Schema\ColumnType $type): string;

    /** Refuses a key (primary, unique, foreign, index) the dialect cannot build on this type. */
    public function checkKeyType(\EugeneErg\Preparer\Schema\ColumnType $type, string $column): void;

    public function supports(DdlFeature $feature): bool;

    public function truncate(string $table, bool $restartIdentity, bool $cascade): string;

    public function dropIndex(string $index, string $table, ?string $schema, bool $ifExists): string;

    /** The clause of ALTER TABLE that drops it. */
    public function dropConstraint(\EugeneErg\Preparer\Schema\Constraint|string $constraint, string $table): string;

    /**
     * The clauses of ALTER TABLE that make the column what $definition says.
     *
     * @param string|null $generated the clause of a generated column (generatedColumn()), null for a plain one
     * @param string|null $was the same of the column as it is
     * @return list<string>
     */
    public function alterColumn(string $column, string $definition, string $type, bool $nullable, ?string $default, ?string $generated, ?string $was): array;

    /** The value of a generated column in the form its type is kept in: writeColumn(), of functions a generated column takes. */
    public function generatedValue(\EugeneErg\Preparer\Schema\ColumnType $type, string $sql): string;

    /** GENERATED ALWAYS AS ($expression) STORED, or VIRTUAL: computed when read. */
    public function generatedColumn(string $expression, bool $stored): string;

    /** The new name in ALTER TABLE … RENAME TO. */
    public function renameTo(string $name, ?string $schema): string;

    /**
     * A Values array as a derived table, without its alias.
     *
     * @param list<list<string>> $rows rendered cells; the first row's cells are already cast
     * @param list<string> $columns
     * @return array{string, string} [body, text after the alias: a column list or ""]
     */
    public function values(array $rows, array $columns): array;

    /** INSERT INTO t (…) WITH … SELECT (MySQL) rather than WITH … INSERT INTO t (…) SELECT. */
    public function withInsideInsert(): bool;

    /** INTERSECT / EXCEPT exist (MySQL from 8.0.31). */
    public function supportsSetOperator(SetOperator $operator): bool;

    /** Equal, NULL counting as equal to NULL. */
    public function nullSafeEquals(string $left, string $right): string;

    /** INSERT … ON CONFLICT (PostgreSQL); otherwise ON DUPLICATE KEY UPDATE. */
    public function supportsOnConflict(): bool;

    /** SELECT DISTINCT ON (…). */
    public function supportsDistinctOn(): bool;

    /** INSERT … VALUES (…) AS alias, to name the new row (MySQL 8.0.19). */
    public function supportsRowAlias(): bool;

    /** SET a = …, b = …: each value sees the columns assigned before it (MySQL), not the old row. */
    public function assignsInOrder(): bool;

    public function supportsLock(LockMode $mode, LockWait $wait): bool;

    /**
     * A WITH entry read from two places is computed once, also with randomness in it: checked on a real
     * database (PostgreSQL by its documentation; MySQL from the version our CI ran it on).
     */
    public function computesWithOnce(): bool;

    /** The hint after AS in WITH: computed once for sure, or left to the planner. */
    public function withMaterialized(bool $once): string;

    /** A random number from 0 to 1, new per row. */
    public function random(): string;

    /**
     * A function of the common set, written so that it means the same in this dialect (docs/functions.md).
     *
     * @param list<string> $args the arguments, written
     * @param list<SqlType> $types their types
     */
    public function call(Func $fn, ?string $option, array $args, array $types): string;

    /**
     * Whether the texts, read as one document whose parts no phrase crosses, have what $search asks
     * (docs/search.md); false when all of them are NULL. $param binds a value and gives its placeholder;
     * $columns: the texts are columns of a table (MySQL searches only those).
     *
     * @param non-empty-list<string> $texts
     * @param \Closure(string): string $param
     */
    public function textMatch(array $texts, \EugeneErg\Preparer\Expression\TextSearch $search, \Closure $param, bool $columns): string;

    /**
     * How well the texts answer $search (docs/search.md), 0 for NULL: 'occurrences' — how many times the
     * needed words and phrases are in them, between word boundaries, case aside; 'rank' — PostgreSQL's ts_rank.
     *
     * @param non-empty-list<string> $texts
     * @param \Closure(string): string $param
     * @param 'occurrences'|'rank' $measure
     */
    public function textScore(array $texts, \EugeneErg\Preparer\Expression\TextSearch $search, \Closure $param, string $measure): string;

    /**
     * The search in PostgreSQL's tsvector $vector (docs/search.md): whether it has it, false for NULL; with
     * $rank, its ts_rank, 0 for NULL. MySQL has no tsvector: E15.
     *
     * @param \Closure(string): string $param
     */
    public function vectorSearch(string $vector, \EugeneErg\Preparer\Expression\TextSearch $search, \Closure $param, bool $rank): string;

    /** CREATE INDEX of figures (docs/geometry.md); MySQL's SPATIAL takes no NULL: E15 for a nullable column. */
    public function spatialIndex(string $name, string $table, string $column, bool $nullable, \EugeneErg\Preparer\Schema\ColumnType $type): string;

    /** CREATE INDEX of a tsvector column for its search (docs/search.md); E15 in MySQL. */
    public function vectorIndex(string $name, string $table, string $column): string;

    /**
     * The clause that makes a column generated (GENERATED ALWAYS AS (…) STORED), null for none: a tsvector
     * of its source columns (docs/search.md).
     */
    public function generatedClause(\EugeneErg\Preparer\Schema\ColumnType $type): ?string;

    /** Whether textMatch() finds rows the running transaction has not committed yet. */
    public function searchSeesUncommitted(): bool;

    /**
     * CREATE INDEX for full-text search on the columns, read as one document (docs/search.md), the
     * statements to run in order; $language: 'simple' or a PostgreSQL text search configuration.
     *
     * @param non-empty-list<string> $columns
     * @return non-empty-list<string>
     */
    public function fulltextIndex(string $name, string $table, array $columns, string $language): array;

    /** key [DESC] with its NULLs where asked; $nullable false: the key has none, so nothing is added for them. */
    public function orderItem(string $key, bool $descending, \EugeneErg\Preparer\Enum\Nulls $nulls, bool $nullable, ?string $test = null): string;

    /** AGG(…) FILTER (WHERE …) (PostgreSQL); otherwise a CASE inside the aggregate. */
    public function supportsAggregateFilter(): bool;

    /**
     * The values joined by a separator, in order.
     *
     * @param list<string> $order
     */
    public function stringAgg(string $value, string $separator, array $order): string;

    /**
     * ARRAY_AGG(value ORDER BY …): NULLs among the elements, NULL over no rows; $filter — only the rows
     * where it holds, when the dialect has no FILTER.
     *
     * @param list<string> $order
     */
    public function arrayAgg(string $value, array $order, \EugeneErg\Preparer\Expression\ArrayOf $of, ?string $filter): string;

    /** BOOL_AND / BOOL_OR, or what gives the same. */
    public function boolAggregate(bool $and): string;

    /** A hint for a statement that joins strings (MySQL: no 1024-byte limit for it); '' when none is needed. */
    public function longConcatHint(): string;

    /** GROUP BY ROLLUP (…) / CUBE / GROUPING SETS; otherwise only … WITH ROLLUP. */
    public function supportsGroupingSets(): bool;

    /** A date with its offset ('2026-01-02 03:00:00.000000+03:00') as a moment: the same one in any session's zone. */
    public function moment(string $sql): string;

    /** A bare value (a parameter) where a function needs its type: PostgreSQL cannot resolve EXTRACT(YEAR FROM $1). */
    public function typedValue(string $sql, SqlType $type): string;
}
