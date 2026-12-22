<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Compiler\Writing\PostgresWriter;
use EugeneErg\Preparer\Compiler\Writing\QueryWriter;
use EugeneErg\Preparer\Enum\Dimension;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\TypeKind;

final class PostgresDialect implements Dialect
{
    use PostgresReading;

    /**
     * @param bool $questionMarks "?" instead of $1, $2…: PDO takes only "?" and numbers them itself
     * @param string $version the server's, for what came later (WITH INHERIT FALSE from 16)
     */
    public function __construct(private readonly bool $questionMarks = false, private readonly string $version = '16.0')
    {
    }

    public function family(): string
    {
        return 'postgres';
    }

    public function atLeast(string $version): bool
    {
        return version_compare($this->version, $version, '>=');
    }

    public function quote(string $identifier): string
    {
        return self::identifier($identifier);
    }

    public static function identifier(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    public function literal(int|float|string|bool|null $value): string
    {
        return Literals::write($value, static fn (string $s): string => "'" . str_replace("'", "''", $s) . "'");
    }

    public function columnType(ColumnType $type): string
    {
        // a type of the database's own, read from it: made as it was
        if (PostgresColumns::native($type)) {
            return (string) $type->raw;
        }

        return match ($type->kind) {
            TypeKind::Integer => match (true) {
                // the nearest type that holds the range; typeCheck() keeps the rest
                $type->bytes === 8 && $type->unsigned => 'numeric(20, 0)',
                $type->bytes === 8 || ($type->bytes === 4 && $type->unsigned) => 'bigint',
                $type->bytes <= 2 && !($type->bytes === 2 && $type->unsigned) => 'smallint',
                default => 'integer',
            },
            TypeKind::Decimal => sprintf('numeric(%d, %d)', $type->precision, $type->scale),
            TypeKind::Float => $type->bytes === 4 ? 'real' : 'double precision',
            TypeKind::String => $this->stringType($type),
            TypeKind::Boolean => 'boolean',
            TypeKind::Date => 'date',
            TypeKind::Time => ($type->fraction === 6 ? 'time' : sprintf('time(%d)', $type->fraction)) . ($type->timeZone ? ' with time zone' : ''),
            TypeKind::DateTime => match (true) {
                $type->fraction === 6 => $type->timeZone ? 'timestamptz' : 'timestamp',
                default => sprintf('timestamp(%d)', $type->fraction) . ($type->timeZone ? ' with time zone' : ''),
            },
            TypeKind::Json => $type->verbatim ? 'json' : 'jsonb',
            TypeKind::Months => 'interval year to month',
            TypeKind::Duration => 'interval day to second(6)',
            TypeKind::Interval => 'interval',
            // an array of arrays is jsonb: T[] can only be a matrix
            TypeKind::Range => PostgresRanges::columnType($type->element ?? throw new \LogicException('A range without ends.')),
            TypeKind::MultiRange => PostgresRanges::columnType($type->element ?? throw new \LogicException('A range without ends.'), true),
            TypeKind::Array => match (true) {
                // a matrix: T[] of two dimensions (docs/arrays.md)
                $type->matrix => $this->columnType($type->element->element ?? throw new \LogicException('A matrix without elements.')) . '[]',
                $type->element?->kind === TypeKind::Array => 'jsonb',
                default => $this->columnType($type->element ?? throw new \LogicException('An array without elements.')) . '[]',
            },
            TypeKind::Uuid => 'uuid',
            TypeKind::Bytes => 'bytea',
            TypeKind::Year => 'smallint',
            TypeKind::Bits => sprintf('bit(%d)', $type->length),
            TypeKind::Money => 'money',
            TypeKind::Macaddr => $type->bytes === 8 ? 'macaddr8' : 'macaddr',
            TypeKind::Inet => 'inet',
            TypeKind::Cidr => 'cidr',
            TypeKind::TextVector => 'tsvector',
            TypeKind::Point, TypeKind::SolidPolygon, TypeKind::Path, TypeKind::Segment, TypeKind::Box, TypeKind::Circle, TypeKind::Line => $type->sqlType()->value, // point, polygon, path, lseg, box
            // PostGIS: geometry(Point, 4326); geography only as read from a database
            // of any dimension — geometry alone: PostGIS names no such type, a CHECK holds the rest (typeCheck)
            TypeKind::Geometry => ($type->geography ? 'geography' : 'geometry') . ($type->dimension === Dimension::Any || $type->shape === null && $type->srid === null && $type->dimension === Dimension::XY ? ''
                : '(' . ($type->shape ?? 'Geometry') . $type->dimension->suffix() . ($type->srid === null ? '' : ', ' . $type->srid) . ')'),
            // its own enum (docs/ddl.md, Т1); as text and a CHECK where it cannot be one (citext) or was made so
            TypeKind::Enum => PostgresColumns::nativeEnum($type) ? PostgresColumns::enumType($type) : ($type->caseInsensitive ? 'citext' : 'text'),
            // an array of its own enum: PostgreSQL has no set (docs/set.md)
            TypeKind::Set => PostgresColumns::enumType($type) . '[]',
            TypeKind::Raw => (string) $type->raw,
        };
    }

    /** Of what the functions use (docs/geometry.md): on the Earth the column's geography, a solid polygon's figure. */
    public function spatialIndex(string $name, string $table, string $column, bool $nullable, ColumnType $type): string
    {
        $of = $this->quote($column);
        $of = match (true) {
            $type->kind === TypeKind::Line => throw new PlacementException(PlacementError::FeatureNotSupported, 'PostgreSQL has no index of endless lines (docs/geometry.md).'),
            $type->kind === TypeKind::Circle => $of,
            $type->sqlType()->isPlaneFigure() => '(' . PostgresFigures::figure($of, $type->sqlType()) . ')',
            $type->srid === 4326 => "(CAST($of AS geography))",
            default => $of,
        };

        return 'CREATE INDEX ' . $this->quote($name) . ' ON ' . $table . " USING gist ($of)";
    }

    public function vectorIndex(string $name, string $table, string $column): string
    {
        return 'CREATE INDEX ' . $this->quote($name) . ' ON ' . $table . ' USING gin (' . $this->quote($column) . ')';
    }

    public function generatedClause(ColumnType $type): ?string
    {
        if ($type->kind !== TypeKind::TextVector) {
            return null;
        }

        return match (true) {
            $type->sources !== [] => 'GENERATED ALWAYS AS (' . PostgresSearch::tsVector(array_map(fn (string $name): string => $this->quote($name), $type->sources), (string) $type->language) . ') STORED',
            $type->generated !== null => 'GENERATED ALWAYS AS (' . $type->generated . ') STORED',
            default => null,
        };
    }

    /** @return non-empty-list<string> */
    public function fulltextIndex(string $name, string $table, array $columns, string $language): array
    {
        $vector = PostgresSearch::tsVector(array_map(fn (string $name): string => $this->quote($name), $columns), $language);

        return ['CREATE INDEX ' . $this->quote($name) . ' ON ' . $table . ' USING gin (' . $vector . ')'];
    }

    /** citext for a case-insensitive string (the extension must be there); accents have no such type. */
    private function stringType(ColumnType $type): string
    {
        if ($type->accentInsensitive) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'A string without regard to accents: PostgreSQL has no such type.');
        }

        return match (true) {
            $type->caseInsensitive => 'citext',
            $type->length === null => 'text', // a limit in bytes is a CHECK
            $type->fixed => sprintf('char(%d)', $type->length),
            default => sprintf('varchar(%d)', $type->length),
        };
    }

    public function typeCheck(ColumnType $type, string $column): ?string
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
            $type->kind === TypeKind::Enum => sprintf('%s IN (%s)', $column, implode(', ', array_map(fn (string $v): string => $this->literal($v), $type->values))),
            $type->kind === TypeKind::Bytes && $type->length !== null
                => sprintf('octet_length(%s) %s %d', $column, $type->fixed ? '=' : '<=', $type->length),
            default => null,
        };
    }

    public function identityClause(): string
    {
        return 'GENERATED BY DEFAULT AS IDENTITY';
    }

    public function defaultClause(string $value, bool $isLiteral, bool $isNow, ColumnType $type): string
    {
        return 'DEFAULT ' . ($isLiteral || $isNow ? ($isNow ? 'CURRENT_TIMESTAMP' : $value) : '(' . $value . ')');
    }

    public function checkKeyType(ColumnType $type, string $column): void
    {
    }

    public function supports(DdlFeature $feature): bool
    {
        return $feature !== DdlFeature::ReplaceMaterializedView && $feature !== DdlFeature::RenameWithOtherChanges;
    }

    public function truncate(string $table, bool $restartIdentity, bool $cascade): string
    {
        return 'TRUNCATE TABLE ' . $table . ($restartIdentity ? ' RESTART IDENTITY' : ' CONTINUE IDENTITY') . ($cascade ? ' CASCADE' : '');
    }

    public function dropIndex(string $index, string $table, ?string $schema, bool $ifExists): string
    {
        return 'DROP INDEX ' . ($ifExists ? 'IF EXISTS ' : '') . ($schema === null ? '' : $this->quote($schema) . '.') . $this->quote($index);
    }

    public function dropConstraint(Constraint|string $constraint, string $table): string
    {
        return 'DROP CONSTRAINT ' . $this->quote(is_string($constraint) ? $constraint : $constraint->nameIn($table));
    }

    public function generatedValue(ColumnType $type, string $sql): string
    {
        if ($type->kind !== TypeKind::Enum || !PostgresColumns::nativeEnum($type)) {
            return PostgresColumns::writeColumn($type, $sql);
        }

        // PostgreSQL counts text::enum as one that may change, and takes none such here: the values are written out
        $enum = PostgresColumns::enumType($type);
        $values = implode(' ', array_map(fn (string $v): string => 'WHEN ' . $this->literal($v) . ' THEN CAST(' . $this->literal($v) . " AS $enum)", $type->values));

        return "CASE CAST($sql AS text) $values ELSE CASE WHEN CAST(CAST($sql AS text) || ' is no value of the enum' AS integer) IS NULL THEN CAST(NULL AS $enum) END END";
    }

    public function generatedColumn(string $expression, bool $stored): string
    {
        return $stored || $this->atLeast('18')
            ? "GENERATED ALWAYS AS ($expression) " . ($stored ? 'STORED' : 'VIRTUAL')
            : throw new PlacementException(PlacementError::FeatureNotSupported, 'PostgreSQL computes a column when read from version 18 on: before it only stored: true (docs/ddl.md).');
    }

    public function alterColumn(string $column, string $definition, string $type, bool $nullable, ?string $default, ?string $generated, ?string $was): array
    {
        $of = 'ALTER COLUMN ' . $column;

        return [
            "$of TYPE $type",
            "$of " . ($nullable ? 'DROP NOT NULL' : 'SET NOT NULL'),
            ...match (true) {
                $generated !== null && $generated === $was => [],
                $generated !== null => $was !== null && $this->atLeast('17') && substr($generated, -7) === substr($was, -7)
                    ? ["$of SET EXPRESSION AS " . substr($generated, strlen('GENERATED ALWAYS AS '), -7)]
                    : throw new PlacementException(PlacementError::FeatureNotSupported, 'PostgreSQL makes no plain column generated, and changes an expression from version 17 on: drop the column and add it anew (docs/ddl.md).'),
                $was !== null => ["$of DROP EXPRESSION", ...($default === null ? [] : ["$of SET $default"])],
                default => ["$of " . ($default === null ? 'DROP DEFAULT' : 'SET ' . $default)],
            },
        ];
    }

    public function renameTo(string $name, ?string $schema): string
    {
        return $this->quote($name);
    }

    /**
     * The types a column needs made before it and dropped after it: an enum's (docs/ddl.md, Т1).
     *
     * @return array{create: list<string>, drop: list<string>}
     */
    public function columnTypes(ColumnType $type): array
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
            'create' => ["CREATE TYPE $name AS ENUM (" . implode(', ', array_map(fn (string $v): string => $this->literal($v), $type->values)) . ')',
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
    public function retypeEnum(string $table, string $column, ColumnType $type): array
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
            'ALTER TYPE ' . PostgresColumns::enumType($new) . ' RENAME TO ' . $this->quote($name),
        ];
    }

    public function writer(bool $inline = false): QueryWriter
    {
        return new PostgresWriter($this, $inline, $this->questionMarks);
    }
}
