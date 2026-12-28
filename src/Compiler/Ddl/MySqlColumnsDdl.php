<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Compiler\Dialect\MySqlArrays;
use EugeneErg\Preparer\Compiler\Dialect\MySqlColumns;
use EugeneErg\Preparer\Compiler\Dialect\MySqlDates;
use EugeneErg\Preparer\Compiler\Dialect\MySqlInet;
use EugeneErg\Preparer\Compiler\Dialect\MySqlRefusal;
use EugeneErg\Preparer\Enum\Dimension;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;

/** @internal */
final class MySqlColumnsDdl extends ColumnsDdl
{
    /** TINY…, plain, MEDIUM… and LONG… TEXT or BLOB: the bytes each holds */
    private const SIZES = [255, 65535, 16777215];

    private const CASE_SENSITIVE = 'utf8mb4_0900_as_cs';

    public function type(ColumnType $type): string
    {
        return match ($type->kind) {
            TypeKind::Integer => ['', 'TINYINT', 'SMALLINT', 'MEDIUMINT', 'INT', '', '', '', 'BIGINT'][(int) $type->bytes]
                . ($type->unsigned ? ' UNSIGNED' : ''),
            TypeKind::Decimal => sprintf('DECIMAL(%d, %d)', $type->precision, $type->scale),
            TypeKind::Float => $type->bytes === 4 ? 'FLOAT' : 'DOUBLE',
            TypeKind::String => match (true) {
                $type->bytes !== null => self::sized($type->bytes, 'TEXT'),
                $type->length === null => 'LONGTEXT', // TEXT stops at 64 KB
                $type->fixed => sprintf('CHAR(%d)', $type->length),
                default => sprintf('VARCHAR(%d)', $type->length),
            } . ' COLLATE ' . $this->collation($type),
            TypeKind::Boolean => 'BOOLEAN',
            TypeKind::Date => 'DATE',
            TypeKind::Time => $type->timeZone
                ? throw new PlacementException(PlacementError::FeatureNotSupported, 'A time of day with a time zone: MySQL has none.')
                : 'TIME' . ($type->fraction === 0 ? '' : sprintf('(%d)', $type->fraction)),
            // TIMESTAMP keeps a moment (UTC inside, the session's zone outside); DATETIME a wall-clock time
            TypeKind::DateTime => ($type->timeZone ? 'TIMESTAMP' : 'DATETIME') . ($type->fraction === 0 ? '' : sprintf('(%d)', $type->fraction)),
            TypeKind::Json => $type->verbatim ? 'LONGTEXT COLLATE utf8mb4_bin' : 'JSON', // JSON would normalize the text
            // no interval type: a number, and a CHECK of ours that says which (read back into the type)
            TypeKind::Months => 'INT',
            TypeKind::Duration => 'BIGINT',
            TypeKind::Interval => 'VARCHAR(48)', // '14 93784.000007': months, seconds
            TypeKind::Set => 'SET(' . implode(', ', array_map(fn (string $v): string => $this->text->spelling->literal($v), $type->values)) . ')',
            TypeKind::Inet, TypeKind::Cidr => 'VARBINARY(17)', // the address's bytes and the mask's (MySqlInet)
            TypeKind::Range, TypeKind::MultiRange => 'JSON', // a JSON value of ours (MySqlRanges, MySqlMultiRanges), kept by a CHECK
            TypeKind::Array => $type->matrix
                ? throw new PlacementException(PlacementError::FeatureNotSupported, 'A matrix is PostgreSQL\'s own: in MySQL an array of arrays is Column::array(Column::array(…)) (docs/arrays.md).')
                : 'JSON', // a JSON array; its elements kept by a CHECK of ours (typeCheck)
            TypeKind::Uuid => 'CHAR(36) COLLATE utf8mb4_0900_as_ci', // PostgreSQL reads 'A1…' and 'a1…' as one uuid
            TypeKind::Bytes => match (true) {
                $type->length === null => 'LONGBLOB',
                !$type->fixed && in_array($type->length, self::SIZES, true) => self::sized($type->length, 'BLOB'),
                $type->fixed => sprintf('BINARY(%d)', $type->length),
                default => sprintf('VARBINARY(%d)', $type->length),
            },
            TypeKind::Year => 'YEAR',
            TypeKind::Bits => sprintf('BIT(%d)', $type->length),
            TypeKind::Money => 'DECIMAL(19, 2)',
            TypeKind::Macaddr => ($type->bytes === 8 ? 'CHAR(23)' : 'CHAR(17)') . ' COLLATE utf8mb4_bin', // one spelling, kept by writeColumn and a CHECK
            TypeKind::Enum => 'ENUM(' . implode(', ', array_map(fn (string $v): string => $this->text->spelling->literal($v), $type->values)) . ') COLLATE ' . $this->collation($type),
            TypeKind::Raw => (string) $type->raw,
            // the words of a text with their places: in MySQL its FULLTEXT index, no value (docs/search.md)
            TypeKind::Point => 'POINT SRID 0',
            TypeKind::SolidPolygon => 'POLYGON SRID 0', // its holes refused by a CHECK
            // a closed one is the only line of a MULTILINESTRING: JSON would lose the last digit of a coordinate
            TypeKind::Path => 'GEOMETRY SRID 0',
            TypeKind::Segment, TypeKind::Circle, TypeKind::Line => 'LINESTRING SRID 0',
            TypeKind::Box => 'POLYGON SRID 0',
            // POINT SRID 4326: the SRID kept with the type, as SHOW CREATE TABLE writes it
            TypeKind::Geometry => !in_array($type->dimension, [Dimension::XY, Dimension::Any], true) ? throw MySqlRefusal::flat() : strtoupper($type->shape ?? 'Geometry') . ($type->srid === null ? '' : ' SRID ' . $type->srid),
            TypeKind::TextVector => throw new PlacementException(PlacementError::FeatureNotSupported, 'MySQL has no tsvector: Sql::search() over the text columns, with a FULLTEXT index of them (docs/search.md).'),
        };
    }

    public function check(ColumnType $type, string $column): ?string
    {
        return match (true) {
            // TEXT holds 65535 bytes; a limit between the sizes is a CHECK
            $type->kind === TypeKind::String && $type->bytes !== null && !in_array($type->bytes, [...self::SIZES, 4294967295], true)
                => sprintf('LENGTH(%s) <= %d', $column, $type->bytes),
            $type->kind === TypeKind::Inet || $type->kind === TypeKind::Cidr => MySqlInet::check($column, $type->kind === TypeKind::Cidr),
            $type->kind === TypeKind::SolidPolygon => sprintf('ST_NumInteriorRings(%s) = 0', $column),
            // a rectangle is the polygon of its own bounds, written in one order of corners
            $type->kind === TypeKind::Box => sprintf('%1$s = ST_Envelope(%1$s)', $column),
            // x y, r 0 and a b, c 0: the numbers exact (docs/geometry.md)
            $type->kind === TypeKind::Circle => sprintf('ST_NumPoints(%1$s) = 2 AND ST_Y(ST_EndPoint(%1$s)) = 0 AND ST_X(ST_EndPoint(%1$s)) >= 0', $column),
            $type->kind === TypeKind::Line => sprintf('ST_NumPoints(%1$s) = 2 AND ST_Y(ST_EndPoint(%1$s)) = 0 AND (ABS(ST_X(ST_StartPoint(%1$s))) > 0.000001 OR ABS(ST_Y(ST_StartPoint(%1$s))) > 0.000001)', $column),
            $type->kind === TypeKind::Segment => sprintf('ST_NumPoints(%s) = 2', $column),
            $type->kind === TypeKind::Path => sprintf(
                "ST_GeometryType(%1\$s) = 'LINESTRING' OR (ST_GeometryType(%1\$s) = 'MULTILINESTRING' AND ST_NumGeometries(%1\$s) = 1 AND ST_IsClosed(%1\$s) = 1)",
                $column,
            ),
            $type->kind === TypeKind::Macaddr => sprintf("REGEXP_LIKE(%s, '^([0-9a-f]{2}:){%d}[0-9a-f]{2}$', 'c')", $column, $type->bytes === 8 ? 7 : 5),
            $type->kind === TypeKind::Json && $type->verbatim => sprintf('JSON_VALID(%s)', $column),
            // the standard's bounds: 9999 years of months; 99999999 days of microseconds
            $type->kind === TypeKind::Months => sprintf('%s BETWEEN %d AND %d', $column, -MySqlDates::MONTHS, MySqlDates::MONTHS),
            $type->kind === TypeKind::Duration => sprintf('%s BETWEEN %d AND %d', $column, -MySqlDates::MICROSECONDS, MySqlDates::MICROSECONDS),
            $type->kind === TypeKind::Interval => sprintf("REGEXP_LIKE(%s, '%s')", $column, MySqlDates::INTERVAL_TEXT),
            $type->kind === TypeKind::Array => sprintf('JSON_SCHEMA_VALID(%s, %s)', $this->text->spelling->literal(MySqlArrays::schema($type)), $column),
            in_array($type->kind, [TypeKind::Range, TypeKind::MultiRange], true) => sprintf('JSON_SCHEMA_VALID(%s, %s)', $this->text->spelling->literal(MySqlArrays::rangeSchema($type)), $column),
            default => null,
        };
    }

    protected function identity(): string
    {
        return 'AUTO_INCREMENT';
    }

    /** TEXT, BLOB and JSON take a default only as an expression in parentheses (8.0.13+). */
    public function default(string $value, bool $isLiteral, bool $isNow, ColumnType $type): string
    {
        if ($isNow) {
            // the default's fractions must be the column's: DATETIME(6) takes CURRENT_TIMESTAMP(6)
            return 'DEFAULT CURRENT_TIMESTAMP' . ((int) $type->fraction > 0 ? '(' . $type->fraction . ')' : '');
        }

        // TIME '08:00', DATE '2026-01-02': the column says the type, and a plain default takes no CAST
        if ($isLiteral && preg_match("/^CAST\\(('[^']*') AS (?:DATE|TIME|DATETIME)(?:\\(6\\))?\\)$/D", $value, $m) === 1) {
            $value = $m[1];
        }

        // bytes too: of a plain default information_schema keeps only what is before a NUL
        $blob = self::isBlob($type) || $type->kind === TypeKind::Bytes;

        return 'DEFAULT ' . ($isLiteral && !$blob ? $value : '(' . $value . ')');
    }

    public function checkKeyType(ColumnType $type, string $column): void
    {
        if (self::isBlob($type)) {
            throw new PlacementException(
                PlacementError::FeatureNotSupported,
                sprintf('MySQL cannot build a key on "%s" (TEXT, BLOB or JSON) without a prefix length: make it varchar(n).', $column),
            );
        }
    }

    /** A collation stands after its character set there. */
    public function parameter(ColumnType $type): string
    {
        return str_replace(' COLLATE ', ' CHARACTER SET utf8mb4 COLLATE ', $this->type($type));
    }

    protected function generatedValue(ColumnType $type, string $sql): string
    {
        return MySqlColumns::writeColumn($type, $sql);
    }

    protected function generatedColumn(string $expression, bool $stored): string
    {
        return "GENERATED ALWAYS AS ($expression) " . ($stored ? 'STORED' : 'VIRTUAL');
    }

    /** MySQL changes a column by writing it anew. */
    public function altered(string $column, string $definition, string $type, bool $nullable, ?string $default, ?string $generated, ?string $was): array
    {
        return [(str_starts_with($definition, $column . ' ') ? 'MODIFY COLUMN ' : 'CHANGE COLUMN ' . $column . ' ') . $definition];
    }

    /** The smallest TEXT / BLOB that holds $bytes; a CHECK keeps a limit between the sizes. */
    private static function sized(int $bytes, string $family): string
    {
        foreach (array_combine(self::SIZES, ['TINY', '', 'MEDIUM']) as $size => $prefix) {
            if ($bytes <= $size) {
                return $prefix . $family;
            }
        }

        return 'LONG' . $family;
    }

    /** Strings compare as in PostgreSQL and PHP unless the type says otherwise: the server's default would not. */
    private function collation(ColumnType $type): string
    {
        return match (true) {
            !$type->caseInsensitive && !$type->accentInsensitive => self::CASE_SENSITIVE,
            !$type->accentInsensitive => 'utf8mb4_0900_as_ci',
            $type->caseInsensitive => 'utf8mb4_0900_ai_ci',
            default => throw new PlacementException(PlacementError::FeatureNotSupported, 'Accents ignored but case kept: MySQL has no such collation.'),
        };
    }

    /** LONGTEXT, LONGBLOB, JSON: no plain default, no key without a prefix. */
    private static function isBlob(ColumnType $type): bool
    {
        return $type->kind === TypeKind::Json
            || ($type->kind === TypeKind::String && ($type->length === null || $type->bytes !== null))
            || ($type->kind === TypeKind::Bytes && ($type->length === null || (!$type->fixed && in_array($type->length, self::SIZES, true))));
    }
}
