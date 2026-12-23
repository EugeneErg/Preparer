<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Compiler\Dialect\PostgresArrays;
use EugeneErg\Preparer\Compiler\Dialect\PostgresColumns;
use EugeneErg\Preparer\Compiler\Dialect\PostgresFigures;
use EugeneErg\Preparer\Compiler\Dialect\PostgresSearch;
use EugeneErg\Preparer\Enum\Dimension;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\DbFunction;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\TypeKind;

/**
 * DDL of PostgreSQL.
 *
 * @internal
 */
final class PostgresDdl extends StandardDdl
{
    protected function columnType(ColumnType $type): string
    {
        return PostgresColumns::columnType($type);
    }

    /** Of what the functions use (docs/geometry.md): on the Earth the column's geography, a solid polygon's figure. */
    protected function spatialIndex(string $name, string $table, string $column, bool $nullable, ColumnType $type): string
    {
        $of = $this->spelling->quote($column);
        $of = match (true) {
            $type->kind === TypeKind::Line => throw new PlacementException(PlacementError::FeatureNotSupported, 'PostgreSQL has no index of endless lines (docs/geometry.md).'),
            $type->kind === TypeKind::Circle => $of,
            $type->sqlType()->isPlaneFigure() => '(' . PostgresFigures::figure($of, $type->sqlType()) . ')',
            $type->srid === 4326 => "(CAST($of AS geography))",
            default => $of,
        };

        return 'CREATE INDEX ' . $this->spelling->quote($name) . ' ON ' . $table . " USING gist ($of)";
    }

    protected function vectorIndex(string $name, string $table, string $column): string
    {
        return 'CREATE INDEX ' . $this->spelling->quote($name) . ' ON ' . $table . ' USING gin (' . $this->spelling->quote($column) . ')';
    }

    protected function generatedClause(ColumnType $type): ?string
    {
        if ($type->kind !== TypeKind::TextVector) {
            return null;
        }

        return match (true) {
            $type->sources !== [] => 'GENERATED ALWAYS AS (' . PostgresSearch::tsVector(array_map(fn (string $name): string => $this->spelling->quote($name), $type->sources), (string) $type->language) . ') STORED',
            $type->generated !== null => 'GENERATED ALWAYS AS (' . $type->generated . ') STORED',
            default => null,
        };
    }

    protected function fulltextIndex(string $name, string $table, array $columns, string $language): array
    {
        $vector = PostgresSearch::tsVector(array_map(fn (string $name): string => $this->spelling->quote($name), $columns), $language);

        return ['CREATE INDEX ' . $this->spelling->quote($name) . ' ON ' . $table . ' USING gin (' . $vector . ')'];
    }

    protected function typeCheck(ColumnType $type, string $column): ?string
    {
        return match (true) {
            // a type of the database's own keeps itself
            PostgresColumns::native($type) => null,
            $type->kind === TypeKind::Integer && !in_array([$type->bytes, $type->unsigned], [[2, false], [4, false], [8, false]], true)
                => sprintf('%s BETWEEN %s AND %s', $column, ...$type->range()),
            $type->kind === TypeKind::String && $type->bytes !== null => sprintf('octet_length(%s) <= %d', $column, $type->bytes),
            $type->kind === TypeKind::String && $type->caseInsensitive && $type->length !== null
                => sprintf('char_length(%s) %s %d', $column, $type->fixed ? '=' : '<=', $type->length),
            $type->kind === TypeKind::Year => sprintf('%1$s = 0 OR %1$s BETWEEN 1901 AND 2155', $column),
            $type->kind === TypeKind::Geometry && !$type->geography => implode(' AND ', array_filter([
                $type->dimension === Dimension::Any && $type->shape !== null ? sprintf("ST_GeometryType(%s) = 'ST_%s'", $column, $type->shape) : '',
                $type->srid === 0 || $type->dimension === Dimension::Any && $type->srid !== null ? sprintf('ST_SRID(%s) = %d', $column, $type->srid) : '',
                $type->dimension === Dimension::XY && $type->shape === null && $type->srid === null ? sprintf('ST_CoordDim(%s) = 2', $column) : '',
                // on the Earth: longitude and latitude within their bounds, as MySQL keeps them (docs/geometry.md)
                $type->srid === 4326 ? sprintf('ST_XMin(%1$s) >= -180 AND ST_XMax(%1$s) <= 180 AND ST_YMin(%1$s) >= -90 AND ST_YMax(%1$s) <= 90', $column) : '',
            ])) ?: null,
            // one dimension (a matrix is another type); the most elements — and so it is known as ours
            $type->kind === TypeKind::Array && $type->matrix
                => sprintf('array_ndims(%1$s) = 2', $column) . ($type->length === null ? '' : sprintf(' AND array_length(%s, 1) <= %d', $column, $type->length)),
            $type->kind === TypeKind::Array && $type->element?->kind === TypeKind::Array => PostgresArrays::jsonCheck($column, $type),
            $type->kind === TypeKind::Array => sprintf('array_ndims(%1$s) <= 1', $column) . ($type->length === null ? '' : sprintf(' AND cardinality(%s) <= %d', $column, $type->length)),
            $type->kind === TypeKind::Enum && PostgresColumns::nativeEnum($type) => null,
            $type->kind === TypeKind::Enum => sprintf('%s IN (%s)', $column, implode(', ', array_map(fn (string $v): string => $this->spelling->literal($v), $type->values))),
            $type->kind === TypeKind::Bytes && $type->length !== null
                => sprintf('octet_length(%s) %s %d', $column, $type->fixed ? '=' : '<=', $type->length),
            default => null,
        };
    }

    protected function defaultClause(string $value, bool $isLiteral, bool $isNow, ColumnType $type): string
    {
        return 'DEFAULT ' . ($isLiteral || $isNow ? ($isNow ? 'CURRENT_TIMESTAMP' : $value) : '(' . $value . ')');
    }

    protected function supports(DdlFeature $feature): bool
    {
        return $feature !== DdlFeature::ReplaceMaterializedView && $feature !== DdlFeature::RenameWithOtherChanges && $feature !== DdlFeature::IndexesOfTable;
    }

    protected function overload(DbFunction $function): string
    {
        return '(' . implode(', ', array_map(fn (Column $c): string => $this->columnType($c->type), $function->parameters)) . ')';
    }

    protected function routineWriter(\Closure $expression, \Closure $query, \Closure $type): RoutineWriter
    {
        return new PostgresRoutine($this->spelling, $expression, $query, $type);
    }

    protected function functionTraits(FunctionBody $body): string
    {
        return $body->random ? 'VOLATILE' : ($body->reads || $body->moments || $body->calls ? 'STABLE' : 'IMMUTABLE');
    }

    protected function functionWritten(string $name, string $rest, bool $orReplace): array
    {
        return ['CREATE ' . ($orReplace ? 'OR REPLACE ' : '') . "FUNCTION $name $rest"];
    }

    protected function argumentPath(string $function, string $parameter, bool $among): array
    {
        return $among ? [$function, $parameter] : [$parameter];
    }

    protected function like(string $table): string
    {
        return '(LIKE ' . $table . ' INCLUDING ALL)';
    }

    protected function concurrently(array $statements): array
    {
        return array_map(static fn (string $s): string => (string) preg_replace('/^(CREATE (?:UNIQUE )?INDEX) /', '$1 CONCURRENTLY ', $s), $statements);
    }

    protected function renameIndex(string $from, string $to, ?string $schema): string
    {
        return 'ALTER INDEX ' . ($schema === null ? '' : $this->spelling->quote($schema) . '.') . $from . ' RENAME TO ' . $to;
    }

    protected function dropIndex(string $index, string $table, ?string $schema, bool $ifExists): string
    {
        return 'DROP INDEX ' . ($ifExists ? 'IF EXISTS ' : '') . ($schema === null ? '' : $this->spelling->quote($schema) . '.') . $this->spelling->quote($index);
    }

    protected function dropConstraint(Constraint|string $constraint, string $table): string
    {
        return 'DROP CONSTRAINT ' . $this->spelling->quote(is_string($constraint) ? $constraint : $constraint->nameIn($table));
    }

    protected function generatedValue(ColumnType $type, string $sql): string
    {
        if ($type->kind !== TypeKind::Enum || !PostgresColumns::nativeEnum($type)) {
            return PostgresColumns::writeColumn($type, $sql);
        }

        // PostgreSQL counts text::enum as one that may change, and takes none such here: the values are written out
        $enum = PostgresColumns::enumType($type);
        $values = implode(' ', array_map(fn (string $v): string => 'WHEN ' . $this->spelling->literal($v) . ' THEN CAST(' . $this->spelling->literal($v) . " AS $enum)", $type->values));

        return "CASE CAST($sql AS text) $values ELSE CASE WHEN CAST(CAST($sql AS text) || ' is no value of the enum' AS integer) IS NULL THEN CAST(NULL AS $enum) END END";
    }

    protected function generatedColumn(string $expression, bool $stored): string
    {
        return $stored || $this->spelling->atLeast('18')
            ? "GENERATED ALWAYS AS ($expression) " . ($stored ? 'STORED' : 'VIRTUAL')
            : throw new PlacementException(PlacementError::FeatureNotSupported, 'PostgreSQL computes a column when read from version 18 on: before it only stored: true (docs/ddl.md).');
    }

    protected function alterColumn(string $column, string $definition, string $type, bool $nullable, ?string $default, ?string $generated, ?string $was): array
    {
        $of = 'ALTER COLUMN ' . $column;

        return [
            "$of TYPE $type",
            "$of " . ($nullable ? 'DROP NOT NULL' : 'SET NOT NULL'),
            ...match (true) {
                $generated !== null && $generated === $was => [],
                $generated !== null => $was !== null && $this->spelling->atLeast('17') && substr($generated, -7) === substr($was, -7)
                    ? ["$of SET EXPRESSION AS " . substr($generated, strlen('GENERATED ALWAYS AS '), -7)]
                    : throw new PlacementException(PlacementError::FeatureNotSupported, 'PostgreSQL makes no plain column generated, and changes an expression from version 17 on: drop the column and add it anew (docs/ddl.md).'),
                $was !== null => ["$of DROP EXPRESSION", ...($default === null ? [] : ["$of SET $default"])],
                default => ["$of " . ($default === null ? 'DROP DEFAULT' : 'SET ' . $default)],
            },
        ];
    }

    protected function renameTo(string $name, ?string $schema): string
    {
        return $this->spelling->quote($name);
    }

    /**
     * The types a column needs made before it and dropped after it: an enum's (docs/ddl.md, Т1).
     *
     * @return array{create: list<string>, drop: list<string>}
     */
    protected function columnTypes(ColumnType $type): array
    {
        // an array of enums: its elements' type
        if ($type->kind === TypeKind::Array && $type->element !== null && $type->element->kind === TypeKind::Enum) {
            return $this->columnTypes($type->element);
        }

        if (!PostgresColumns::nativeEnum($type) && $type->kind !== TypeKind::Set) {
            return ['create' => [], 'drop' => []];
        }

        $name = PostgresColumns::enumType($type);

        return [
            // the enum of a set is marked so: an array of an enum is a set only by it (docs/set.md)
            'create' => ["CREATE TYPE $name AS ENUM (" . implode(', ', array_map(fn (string $v): string => $this->spelling->literal($v), $type->values)) . ')',
                ...($type->kind === TypeKind::Set ? ["COMMENT ON TYPE $name IS 'set'"] : [])],
            'drop' => ["DROP TYPE IF EXISTS $name"],
        ];
    }

    /**
     * A column's enum of other values: a new type, the column moved to it by its text (a value no longer
     * there fails), the old type dropped, the new one named as it.
     *
     * @return list<string> statements around ALTER TABLE: before it, its clause, after it
     */
    protected function retypeEnum(string $table, string $column, ColumnType $type): array
    {
        // a set, an array of enums: arrays of them
        $array = $type->kind === TypeKind::Set || $type->kind === TypeKind::Array ? '[]' : '';
        $type = $type->kind === TypeKind::Array ? ($type->element ?? throw new \LogicException('An array without elements.')) : $type;
        $name = $type->raw ?? throw new \LogicException('An enum of no type name.');
        $new = $type->named($name . '_new', $type->typeSchema);

        return [
            ...$this->columnTypes($new)['create'],
            "ALTER TABLE $table ALTER COLUMN $column TYPE " . PostgresColumns::enumType($new) . "$array USING CAST(CAST($column AS text$array) AS " . PostgresColumns::enumType($new) . "$array)",
            'DROP TYPE IF EXISTS ' . PostgresColumns::enumType($type),
            'ALTER TYPE ' . PostgresColumns::enumType($new) . ' RENAME TO ' . $this->spelling->quote($name),
        ];
    }
}
