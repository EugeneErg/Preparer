<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Schema\Partitioning;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Source\Table;

/**
 * The reading half of a dialect: how to ask the database about its schema and how to understand the
 * answer. The questions return rows of one shape for every dialect (see each method); Planning\SchemaSteps
 * puts them together into Table objects and knows no database.
 */
interface SchemaReading
{
    /** 'postgres' or 'mysql': whose SQL is what our objects do not hold. */
    public function family(): string;

    /**
     * A question of this dialect, to be sent: its "?" written as the compiler writes them.
     *
     * @param list<string|null> $params
     */
    public function asked(string $sql, array $params): CompiledQuery;

    /** The table's name as an index is read with it: quoted. */
    public function name(string $table, ?string $schema): string;

    /** Rows {name}: the base tables of a schema. Parameters: schema (null — the current one). */
    public function tablesSql(): string;

    /**
     * Rows {name, type, nullable, default, identity, collation}, in column order.
     * Parameters: schema, table.
     */
    public function columnsSql(): string;

    /**
     * Rows {name, kind: p|u|f|c, columns: JSON list, ref_schema (null — the table's), ref_table,
     * ref_columns: JSON list, on_delete, on_update: a ReferenceAction value, check: the condition as written}.
     * name is null where the database does not keep one (MySQL's PRIMARY). Parameters: schema, table.
     */
    public function constraintsSql(): string;

    /**
     * Rows {name, unique, parts: JSON list of {expr, column, desc, prefix}, where, …} of the table's indexes
     * that are not a key or constraint of their own. Parameters: schema, table.
     */
    public function indexesSql(): string;

    /**
     * The index as this database writes it where our objects do not hold it (GIN, FULLTEXT, a prefix,
     * INCLUDE…), null where they do.
     *
     * @param array<string, mixed> $index a row of indexesSql()
     */
    public function rawIndex(array $index, string $table): ?string;

    /**
     * The columns of an index of what is inside arrays and JSON, gin() (docs/ddl.md); null for another.
     *
     * @param array<string, mixed> $index
     * @return non-empty-list<string>|null
     */
    public function insideColumns(array $index): ?array;

    /**
     * The columns and the language of a full-text index of ours (docs/search.md), or null: PostgreSQL GIN on
     * to_tsvector('simple' | 'russian' | …, column) or our document of several, MySQL FULLTEXT ('simple').
     *
     * @param array<string, mixed> $index a row of indexesSql()
     * @return array{non-empty-list<string>, string}|null
     */
    public function fulltextColumn(array $index): ?array;

    /**
     * The column of a spatial index (PostgreSQL GiST, MySQL SPATIAL) of one column, or null (docs/geometry.md).
     *
     * @param array<string, mixed> $index a row of indexesSql()
     * @param list<string> $solid the table's columns of solid polygons
     */
    public function spatialColumn(array $index, array $solid): ?string;

    /** Rows {name, materialized}: the views of a schema. Parameter: schema. */
    public function viewsSql(): string;

    /** Rows {definition, materialized, …}: the view's query as the database keeps it. Parameters: schema, view. */
    public function viewSql(): string;

    /**
     * The view's query as text our syntax may take: without what the database adds that the query does not
     * need (MySQL names every table with its database).
     *
     * @param array<string, mixed> $view a row of viewSql()
     */
    public function viewText(array $view): string;

    /** Rows {name}: the functions of a schema that return one value, besides those of extensions. */
    public function functionsSql(): string;

    /**
     * Rows of a function (schema, name): {name, type, …} as those of columnsSql(), the result first with name null;
     * of: which function it is (a name may have several), volatile.
     */
    public function functionSql(): string;

    /** Rows {name}: the procedures of a schema, besides those of extensions. */
    public function proceduresSql(): string;

    /**
     * Rows of a procedure (schema, name), one for each parameter: {name, mode, type, …}, mode IN, OUT or INOUT; one row of
     * mode NULL where it has none. of: which procedure it is.
     */
    public function procedureSql(): string;

    /** Rows {name}: the schemas (MySQL: databases) one may read, without the system ones. */
    public function schemasSql(): string;

    /** {kind, column, name, bound} of the partitions of a table (schema, table), in their order. */
    public function partitionsSql(): string;

    /**
     * {kind, column, name, bound} as an object; null — in partitions some other way.
     *
     * @param non-empty-list<array<string, mixed>> $rows
     */
    public function readPartitions(string $table, array $rows): ?Partitioning;

    /** {name, start, step} of the sequences of a schema (schema), besides those of columns. */
    public function sequencesSql(): string;

    /** @param array<string, mixed> $column a row of columnsSql() */
    public function readType(array $column): ColumnType;

    /**
     * The column's default as our expression, or null for none.
     *
     * @param array<string, mixed> $column
     */
    public function readDefault(array $column, ColumnType $type, Table $table): ?Expression;

    /**
     * The expression of a generated column and whether it is stored; null for a plain one.
     *
     * @param array<string, mixed> $column
     * @return array{string, bool}|null
     */
    public function readGenerated(array $column, ColumnType $type): ?array;

    /** A CHECK as the database wrote it, over the columns of $table; RawSql where the syntax does not take it. */
    public function readCondition(string $sql, Table $table): Expression;

    /**
     * How a column of a result behaves, by what the driver says of it (PDOStatement::getColumnMeta());
     * Unknown where it does not say enough — the value then comes as the driver gave it.
     *
     * @param array<string, mixed> $meta
     */
    public function resultType(array $meta): \EugeneErg\Preparer\Enum\SqlType;

    /** The type with a range CHECK (typeCheck()) folded back into it, or null when the check is not one of ours. */
    public function readRange(ColumnType $type, string $check): ?ColumnType;
}
