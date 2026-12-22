<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Compiler\Writing\MySqlWriter;
use EugeneErg\Preparer\Compiler\Writing\QueryWriter;
use EugeneErg\Preparer\Enum\Dimension;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\ConstraintKind;
use EugeneErg\Preparer\Schema\TypeKind;

/** MySQL 8.0. LATERAL needs 8.0.14, VALUES ROW(…) 8.0.19; below that VALUES becomes UNION ALL. */
final class MySqlDialect implements Dialect
{
    use MySqlReading;

    /**
     * @param array{int, int} $searchWords the shortest and the longest word the server's full-text indexes keep
     *        (innodb_ft_min_token_size, innodb_ft_max_token_size; docs/search.md)
     * @param bool $inTransaction the query runs in an open transaction: a FULLTEXT index sees only committed
     *        rows, so a search there reads the text itself (REGEXP_LIKE), without the index
     */
    public function __construct(
        private readonly string $version = '8.0.19',
        private readonly array $searchWords = [3, 84],
        private readonly bool $inTransaction = false,
    ) {
    }

    public function spatialIndex(string $name, string $table, string $column, bool $nullable, ColumnType $type): string
    {
        if (in_array($type->kind, [TypeKind::Circle, TypeKind::Line], true)) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'MySQL has no index of circles and endless lines: it keeps their numbers (docs/geometry.md).');
        }

        if ($nullable) {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('MySQL\'s SPATIAL index takes no NULL: %s is to be NOT NULL (docs/geometry.md).', $column));
        }

        return 'CREATE SPATIAL INDEX ' . $this->quote($name) . ' ON ' . $table . ' (' . $this->quote($column) . ')';
    }

    public function vectorIndex(string $name, string $table, string $column): string
    {
        throw new PlacementException(PlacementError::FeatureNotSupported, 'MySQL has no tsvector (docs/search.md).');
    }

    public function generatedClause(ColumnType $type): ?string
    {
        return null;
    }

    /**
     * Without stop words, which PostgreSQL's 'simple' does not drop: the setting counts when the index is built.
     *
     * @return non-empty-list<string>
     */
    public function fulltextIndex(string $name, string $table, array $columns, string $language): array
    {
        if ($language !== 'simple') {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('A full-text index in \'%s\': word forms of a language are PostgreSQL\'s alone (docs/search.md).', $language));
        }

        return [
            'SET @preparer_stopwords = @@SESSION.innodb_ft_enable_stopword',
            'SET SESSION innodb_ft_enable_stopword = OFF',
            'CREATE FULLTEXT INDEX ' . $this->quote($name) . ' ON ' . $table . ' (' . implode(', ', array_map(fn (string $name): string => $this->quote($name), $columns)) . ')',
            'SET SESSION innodb_ft_enable_stopword = @preparer_stopwords',
        ];
    }

    public function family(): string
    {
        return 'mysql';
    }

    public function atLeast(string $version): bool
    {
        return version_compare($this->version, $version, '>=');
    }

    public function quote(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    /** Backslashes are escaped too: MySQL reads them as escapes unless NO_BACKSLASH_ESCAPES. */
    public function literal(int|float|string|bool|null $value): string
    {
        return Literals::write($value, static fn (string $s): string => "'" . str_replace(['\\', "'"], ['\\\\', "''"], $s) . "'");
    }

    public function columnType(ColumnType $type): string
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
            TypeKind::Set => 'SET(' . implode(', ', array_map(fn (string $v): string => $this->literal($v), $type->values)) . ')',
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
            TypeKind::Enum => 'ENUM(' . implode(', ', array_map(fn (string $v): string => $this->literal($v), $type->values)) . ') COLLATE ' . $this->collation($type),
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

    /** TINY…, plain, MEDIUM… and LONG… TEXT or BLOB: the bytes each holds */
    private const SIZES = [255, 65535, 16777215];

    /** The bounds of an interval column, which mark it as one (the standard's YEAR(4) TO MONTH, DAY(8) TO SECOND(6)). */
    public const MONTHS = 119999;

    public const MICROSECONDS = 8639999999999999999;

    /** A mixed interval's text: months, then seconds to the microsecond. */
    public const INTERVAL_TEXT = '^-?[0-9]+ -?[0-9]+[.][0-9]{6}$';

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

    private const CASE_SENSITIVE = 'utf8mb4_0900_as_cs';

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

    public function typeCheck(ColumnType $type, string $column): ?string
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
            $type->kind === TypeKind::Months => sprintf('%s BETWEEN %d AND %d', $column, -self::MONTHS, self::MONTHS),
            $type->kind === TypeKind::Duration => sprintf('%s BETWEEN %d AND %d', $column, -self::MICROSECONDS, self::MICROSECONDS),
            $type->kind === TypeKind::Interval => sprintf("REGEXP_LIKE(%s, '%s')", $column, self::INTERVAL_TEXT),
            $type->kind === TypeKind::Array => sprintf('JSON_SCHEMA_VALID(%s, %s)', $this->literal(MySqlArrays::schema($type)), $column),
            in_array($type->kind, [TypeKind::Range, TypeKind::MultiRange], true) => sprintf('JSON_SCHEMA_VALID(%s, %s)', $this->literal(MySqlArrays::rangeSchema($type)), $column),
            default => null,
        };
    }

    public function identityClause(): string
    {
        return 'AUTO_INCREMENT';
    }

    /** TEXT, BLOB and JSON take a default only as an expression in parentheses (8.0.13+). */
    public function defaultClause(string $value, bool $isLiteral, bool $isNow, ColumnType $type): string
    {
        if ($isNow) {
            // the default's fractions must be the column's: DATETIME(6) takes CURRENT_TIMESTAMP(6)
            return 'DEFAULT CURRENT_TIMESTAMP' . ((int) $type->fraction > 0 ? '(' . $type->fraction . ')' : '');
        }

        $blob = self::isBlob($type);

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

    public function supports(DdlFeature $feature): bool
    {
        return match ($feature) {
            DdlFeature::CheckConstraints => version_compare($this->version, '8.0.16', '>='),
            DdlFeature::DropConstraintByName => version_compare($this->version, '8.0.19', '>='),
            DdlFeature::RenameWithOtherChanges => true,
            DdlFeature::MaterializedViews, DdlFeature::Cascade, DdlFeature::IndexIfExists, DdlFeature::PartialIndexes, DdlFeature::IndexNullsOrder,
            DdlFeature::ReplaceMaterializedView, DdlFeature::SetDefaultAction, DdlFeature::DropSchemaRestrict => false,
        };
    }

    public function truncate(string $table, bool $restartIdentity, bool $cascade): string
    {
        if (!$restartIdentity) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'MySQL always restarts AUTO_INCREMENT on TRUNCATE.');
        }

        if ($cascade) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'TRUNCATE … CASCADE.');
        }

        return 'TRUNCATE TABLE ' . $table;
    }

    public function dropIndex(string $index, string $table, ?string $schema, bool $ifExists): string
    {
        if ($ifExists) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'DROP INDEX IF EXISTS.');
        }

        return 'DROP INDEX ' . $this->quote($index) . ' ON ' . $table;
    }

    public function dropConstraint(Constraint|string $constraint, string $table): string
    {
        if (is_string($constraint)) {
            if (!$this->supports(DdlFeature::DropConstraintByName)) {
                throw new PlacementException(PlacementError::FeatureNotSupported, 'DROP CONSTRAINT by name before MySQL 8.0.19: give the constraint itself.');
            }

            return 'DROP CONSTRAINT ' . $this->quote($constraint);
        }

        $name = $this->quote($constraint->nameIn($table));

        return match ($constraint->kind) {
            ConstraintKind::PrimaryKey => 'DROP PRIMARY KEY',
            ConstraintKind::Unique => 'DROP INDEX ' . $name,
            ConstraintKind::ForeignKey => 'DROP FOREIGN KEY ' . $name,
            ConstraintKind::Check => 'DROP CHECK ' . $name,
        };
    }

    /** MySQL changes a column by writing it anew. */
    public function generatedValue(ColumnType $type, string $sql): string
    {
        return MySqlColumns::writeColumn($type, $sql);
    }

    public function generatedColumn(string $expression, bool $stored): string
    {
        return "GENERATED ALWAYS AS ($expression) " . ($stored ? 'STORED' : 'VIRTUAL');
    }

    public function alterColumn(string $column, string $definition, string $type, bool $nullable, ?string $default, ?string $generated, ?string $was): array
    {
        return ['MODIFY COLUMN ' . $definition];
    }

    /** Qualified, or MySQL would move the table into the default database. */
    public function renameTo(string $name, ?string $schema): string
    {
        return ($schema === null ? '' : $this->quote($schema) . '.') . $this->quote($name);
    }

    /** MySQL's ENUM is in the column: no type of its own. */
    public function columnTypes(ColumnType $type): array
    {
        return ['create' => [], 'drop' => []];
    }

    public function retypeEnum(string $table, string $column, ColumnType $type): array
    {
        return [];
    }

    /*
     * A derived table's values taken from the row outside are each a subquery of their own, as in MySqlArrays:
     * MySQL 8.0 refuses a column of the outer row read both there and in a derived table further down
     * ("Reference … not supported (forward reference in item list)").
     */

    /** LONGTEXT, LONGBLOB, JSON: no plain default, no key without a prefix. */
    private static function isBlob(ColumnType $type): bool
    {
        return $type->kind === TypeKind::Json
            || ($type->kind === TypeKind::String && ($type->length === null || $type->bytes !== null))
            || ($type->kind === TypeKind::Bytes && ($type->length === null || (!$type->fixed && in_array($type->length, self::SIZES, true))));
    }

    public function writer(bool $inline = false): QueryWriter
    {
        return new MySqlWriter($this, $inline, $this->searchWords, $this->inTransaction);
    }
}
