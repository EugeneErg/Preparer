# Changelog

## Unreleased

- DDL for PostgreSQL and MySQL 8.0: CREATE TABLE (types, identity, defaults, primary/unique/foreign keys, CHECK), CREATE TABLE … AS query, ALTER TABLE (add/drop/rename/alter column, add/drop constraint), RENAME, TRUNCATE, DROP; indexes on columns and expressions; views and materialized views as sources; schemas: docs/ddl.md.
- One schema for DDL and queries: a table built with columns types `$table->column` (StringType, NumericType…), and an unknown column is an error.
- PHPStan extension: `$table->column` typed from the columns array, unknown columns reported.
- Dialect differences are emulated where the meaning stays the same (PG ALTER split around renames and run in one transaction; MySQL MODIFY COLUMN, DROP INDEX … ON) and refused otherwise: E15. Parameters in DDL: E16.
- `CompiledQuery::statements()`; `Connection::execute()` runs several statements in order.
- Float type for real/double columns.

## 0.2.0 — 2026-12-18

- `Database\Connection` over PDO: picks the compiler from the driver and server version; `fetchAll`, `fetchOne`, `fetchValue`, `execute`; values for :name parameters left open; `QueryException` with SQLSTATE and the SQL.
- Typed rows by the column types of the statement (`CompiledQuery::$columns`): int, numeric as string, bool, DateTimeImmutable.
- `RowMapper` interface for rows as objects.
- `PostgresCompiler(questionMarks: true)` for PDO placeholders.

## 0.1.0 — 2026-12-18

First release of the rewrite. The previous code is kept in the tag `legacy-2023`.

- Object API: tables, Values arrays, unions and queries share one source interface; fields and functions are typed objects.
- Placement: aliases, lifting values out of subqueries, correlation (decorrelated to JOIN … ON where possible, LATERAL otherwise), sibling branches in dependency order, aggregates by the query they are called on, Correlate sources (one value per row, checked by the database), unions with NULL fill and part keys. Ambiguities are refused with coded errors (E1–E14) instead of guessed: docs/placement.md.
- SELECT, INSERT (VALUES or SELECT), UPDATE and DELETE (filters as EXISTS, values as scalar subqueries), EXISTS and IN subqueries.
- Aggregates: count, sum, avg, min, max, nested and of deeper subqueries.
- Functions: IN, LIKE, BETWEEN, CASE, COALESCE, LOWER, UPPER, LENGTH, concatenation, NOW, date parts; a DateTime type.
- Dialects: PostgreSQL and MySQL 8.0 (version-aware: LATERAL from 8.0.14, VALUES ROW from 8.0.19).
- String syntax: SQL with objects interpolated into it, plain table names and aliases, three ways to bind values (bindings, `{$q($v)}`, deferred `CompiledQuery::bind()`): docs/syntax.md.
- PHPStan rule against raw values interpolated into the string syntax.
