<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;

/**
 * A column kept in a form of its own: how queries read it and how it is written.
 *
 * @internal
 */
final class PostgresColumns
{
    public static function readColumn(ColumnType $type, string $sql): string
    {
        // a type of the database's own as its kind: a string its text, oid a number
        if (self::native($type)) {
            return $type->kind === TypeKind::Integer ? "CAST($sql AS bigint)" : "CAST($sql AS text)";
        }

        return match ($type->kind) {
            TypeKind::Bits => "CAST($sql AS bigint)",
            // geography read as the geometry of queries (docs/geometry.md)
            TypeKind::Point, TypeKind::SolidPolygon, TypeKind::Path, TypeKind::Segment, TypeKind::Box, TypeKind::Circle, TypeKind::Line => "CAST($sql AS text)",
            TypeKind::Geometry => $type->geography ? "CAST($sql AS geometry)" : $sql,
            TypeKind::Money => "CAST($sql AS numeric)", // money's own text depends on the server's locale
            // an interval is a number in queries, as in MySQL: months, microseconds
            TypeKind::Months => "CAST(EXTRACT(YEAR FROM $sql) * 12 + EXTRACT(MONTH FROM $sql) AS integer)",
            TypeKind::Duration => "CAST(EXTRACT(EPOCH FROM $sql) * 1000000 AS bigint)",
            // months · 10²⁰ + microseconds; a day of its own (from elsewhere) is 24 hours, as ours
            TypeKind::Interval => "(CAST(EXTRACT(YEAR FROM $sql) * 12 + EXTRACT(MONTH FROM $sql) AS numeric) * " . PostgresDates::SHIFT
                . " + ROUND((EXTRACT(EPOCH FROM $sql) - (EXTRACT(YEAR FROM $sql) * 12 + EXTRACT(MONTH FROM $sql)) * 2592000) * 1000000))",
            // a cidr as the inet of queries: one type meets the other
            TypeKind::Cidr => "CAST($sql AS inet)",
            // an enum as text, as MySQL compares one: = 'other' is false, not an error
            TypeKind::Enum => self::nativeEnum($type) ? "CAST($sql AS text)" : $sql,
            // the array as the bits of its values: the first 1, the second 2 (docs/set.md)
            TypeKind::Set => "(SELECT CASE WHEN sv.s IS NULL THEN NULL ELSE COALESCE((SELECT bit_or(CAST(1 AS bigint) << (array_position("
                . self::textArray($type->values) . ', CAST(u.v AS text)) - 1)) FROM unnest(sv.s) AS u(v)), 0) END FROM (SELECT ' . $sql . ' AS s) AS sv)',
            // int4range as the int8range of queries
            TypeKind::Range => PostgresRanges::columnType($type->element ?? throw new \LogicException('A range without ends.')) === 'int4range'
                ? PostgresRanges::retyped($sql, 'int8range', 'bigint', 'int4range') : $sql,
            TypeKind::MultiRange => PostgresRanges::columnType($type->element ?? throw new \LogicException('A range without ends.'), true) === 'int4multirange'
                ? PostgresRanges::retypedMulti($sql, 'int8multirange', 'int8range', 'bigint', 'int4multirange') : $sql,
            // uuid[] is text[] in queries, as a uuid is a string: compared and joined with strings
            TypeKind::Array => match ($type->element?->kind) {
                // enum[] as text[]: compared as text, as an enum (docs/ddl.md, Т1)
                TypeKind::Uuid, TypeKind::Enum => "CAST($sql AS text[])",
                // a time of day as text: 03:04:05, with six digits when it keeps them — as MySQL's
                TypeKind::Time => PostgresArrays::timeText($sql, (int) $type->element->fraction),
                // an interval[] as the numbers of queries, element by element
                TypeKind::Months, TypeKind::Duration, TypeKind::Interval => "(SELECT CASE WHEN q.a IS NOT NULL THEN ARRAY(SELECT " . self::readColumn($type->element, 'u.e')
                    . " FROM unnest(q.a) WITH ORDINALITY AS u(e, n) ORDER BY u.n) END FROM (SELECT $sql AS a) AS q)",
                default => $sql,
            },
            default => $sql,
        };
    }

    public static function writeColumn(ColumnType $type, string $sql): string
    {
        if (self::native($type)) {
            return "CAST($sql AS {$type->raw})";
        }

        return match ($type->kind) {
            TypeKind::Bits => sprintf('CAST(CAST(%s AS bigint) AS bit(%d))', $sql, $type->length),
            TypeKind::Point, TypeKind::SolidPolygon, TypeKind::Path, TypeKind::Segment, TypeKind::Box, TypeKind::Circle, TypeKind::Line => PostgresFigures::own($sql, $type->sqlType()->value),
            TypeKind::Geometry => $type->geography ? "CAST($sql AS geography)" : $sql,
            TypeKind::Money => "CAST(CAST($sql AS numeric) AS money)",
            TypeKind::Months => "(CAST($sql AS integer) * INTERVAL '1 month')",
            TypeKind::Duration => "(CAST($sql AS bigint) * INTERVAL '1 microsecond')",
            TypeKind::Interval => '(' . PostgresDates::intervalMonths($sql) . " * INTERVAL '1 month' + " . PostgresDates::intervalTime($sql) . " * INTERVAL '1 microsecond')",
            TypeKind::Range => PostgresRanges::columnType($type->element ?? throw new \LogicException('A range without ends.')) === 'int4range'
                ? PostgresRanges::retyped($sql, 'int4range', 'integer', 'int8range') : $sql,
            // through text, as a cidr is read: an address with bits past its mask fails (inet to cidr would drop them)
            TypeKind::Cidr => "CAST(CAST($sql AS text) AS cidr)",
            // text is not assigned to an enum: cast
            TypeKind::Enum => self::nativeEnum($type) ? "CAST(CAST($sql AS text) AS " . self::enumType($type) . ')' : $sql,
            // the bits as the array of their values, in the list's order
            TypeKind::Set => '(SELECT CASE WHEN sw.m IS NULL THEN NULL ELSE CAST(ARRAY(SELECT u.v FROM unnest(' . self::textArray($type->values)
                . ') WITH ORDINALITY AS u(v, i) WHERE (sw.m & (CAST(1 AS bigint) << CAST(u.i - 1 AS integer))) <> 0 ORDER BY u.i) AS ' . self::enumType($type)
                . '[]) END FROM (SELECT CAST(' . $sql . ' AS bigint) AS m) AS sw)',
            TypeKind::MultiRange => PostgresRanges::columnType($type->element ?? throw new \LogicException('A range without ends.'), true) === 'int4multirange'
                ? PostgresRanges::retypedMulti($sql, 'int4multirange', 'int4range', 'integer', 'int8multirange') : $sql,
            TypeKind::Array => match ($type->element?->kind) {
                TypeKind::Uuid => "CAST($sql AS uuid[])",
                TypeKind::Enum => "CAST(CAST($sql AS text[]) AS " . self::enumType($type->element) . '[])',
                TypeKind::Time => sprintf('CAST(%s AS time(%d)[])', $sql, $type->element->fraction),
                TypeKind::Months, TypeKind::Duration, TypeKind::Interval => "(SELECT CASE WHEN q.a IS NOT NULL THEN ARRAY(SELECT " . self::writeColumn($type->element, 'u.e')
                    . ' FROM unnest(q.a) WITH ORDINALITY AS u(e, n) ORDER BY u.n) END FROM (SELECT CAST(' . $sql . ' AS ' . PostgresArrays::element($type->element->sqlType()) . '[]) AS a) AS q)',
                default => $sql,
            },
            default => $sql,
        };
    }

    /** @param list<string> $values */
    public static function textArray(array $values): string
    {
        return 'CAST(ARRAY[' . implode(', ', array_map(static fn (string $v): string => "'" . str_replace("'", "''", $v) . "'", $values)) . '] AS text[])';
    }

    /** Whether a column is of a type of PostgreSQL's own kept by its name: an integer or a string read so. */
    public static function native(ColumnType $type): bool
    {
        return $type->raw !== null && in_array($type->kind, [TypeKind::Integer, TypeKind::String], true);
    }

    /** Whether an enum is PostgreSQL's own type: not one of case insensitive values (citext and a CHECK). */
    public static function nativeEnum(ColumnType $type): bool
    {
        return $type->kind === TypeKind::Enum && !$type->caseInsensitive;
    }

    public static function enumType(ColumnType $type): string
    {
        $name = $type->raw ?? throw new \LogicException('An enum of no type name: a column of a table names it (docs/ddl.md, Т1).');

        return ($type->typeSchema === null ? '' : PostgresDialect::identifier($type->typeSchema) . '.') . PostgresDialect::identifier($name);
    }
}
