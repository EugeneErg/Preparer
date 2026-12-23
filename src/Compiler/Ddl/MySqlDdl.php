<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Compiler\Dialect\MySqlArrays;
use EugeneErg\Preparer\Compiler\Dialect\MySqlColumns;
use EugeneErg\Preparer\Compiler\Dialect\MySqlDates;
use EugeneErg\Preparer\Compiler\Dialect\MySqlInet;
use EugeneErg\Preparer\Compiler\Dialect\MySqlMultiRanges;
use EugeneErg\Preparer\Compiler\Dialect\MySqlRanges;
use EugeneErg\Preparer\Compiler\Dialect\MySqlRefusal;
use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\ColumnChange;
use EugeneErg\Preparer\Enum\Dimension;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Function\Now;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\ConstraintKind;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;

/**
 * DDL of MySQL 8.0.
 *
 * @internal
 */
final class MySqlDdl extends StandardDdl
{
    /** Statements that undo a setting made for others: run though those fail. */
    public const PUTS_BACK = ['SET SESSION innodb_ft_enable_stopword = @preparer_stopwords'];

    /** TINY…, plain, MEDIUM… and LONG… TEXT or BLOB: the bytes each holds */
    private const SIZES = [255, 65535, 16777215];

    private const CASE_SENSITIVE = 'utf8mb4_0900_as_cs';

    protected function spatialIndex(string $name, string $table, string $column, bool $nullable, ColumnType $type): string
    {
        if (in_array($type->kind, [TypeKind::Circle, TypeKind::Line], true)) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'MySQL has no index of circles and endless lines: it keeps their numbers (docs/geometry.md).');
        }

        if ($nullable) {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('MySQL\'s SPATIAL index takes no NULL: %s is to be NOT NULL (docs/geometry.md).', $column));
        }

        return 'CREATE SPATIAL INDEX ' . $this->spelling->quote($name) . ' ON ' . $table . ' (' . $this->spelling->quote($column) . ')';
    }

    protected function vectorIndex(string $name, string $table, string $column): string
    {
        throw new PlacementException(PlacementError::FeatureNotSupported, 'MySQL has no tsvector (docs/search.md).');
    }

    /**
     * Without stop words, which PostgreSQL's 'simple' does not drop: the setting counts when the index is built.
     *
     * @param non-empty-list<string> $columns
     * @return non-empty-list<string>
     */
    protected function fulltextIndex(string $name, string $table, array $columns, string $language): array
    {
        if ($language !== 'simple') {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('A full-text index in \'%s\': word forms of a language are PostgreSQL\'s alone (docs/search.md).', $language));
        }

        return [
            'SET @preparer_stopwords = @@SESSION.innodb_ft_enable_stopword',
            'SET SESSION innodb_ft_enable_stopword = OFF',
            'CREATE FULLTEXT INDEX ' . $this->spelling->quote($name) . ' ON ' . $table . ' (' . implode(', ', array_map(fn (string $name): string => $this->spelling->quote($name), $columns)) . ')',
            ...self::PUTS_BACK,
        ];
    }

    protected function columnType(ColumnType $type): string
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
            TypeKind::Set => 'SET(' . implode(', ', array_map(fn (string $v): string => $this->spelling->literal($v), $type->values)) . ')',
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
            TypeKind::Enum => 'ENUM(' . implode(', ', array_map(fn (string $v): string => $this->spelling->literal($v), $type->values)) . ') COLLATE ' . $this->collation($type),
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

    protected function typeCheck(ColumnType $type, string $column): ?string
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
            $type->kind === TypeKind::Array => sprintf('JSON_SCHEMA_VALID(%s, %s)', $this->spelling->literal(MySqlArrays::schema($type)), $column),
            in_array($type->kind, [TypeKind::Range, TypeKind::MultiRange], true) => sprintf('JSON_SCHEMA_VALID(%s, %s)', $this->spelling->literal(MySqlArrays::rangeSchema($type)), $column),
            default => null,
        };
    }

    protected function identityClause(): string
    {
        return 'AUTO_INCREMENT';
    }

    /** TEXT, BLOB and JSON take a default only as an expression in parentheses (8.0.13+). */
    protected function defaultClause(string $value, bool $isLiteral, bool $isNow, ColumnType $type): string
    {
        if ($isNow) {
            // the default's fractions must be the column's: DATETIME(6) takes CURRENT_TIMESTAMP(6)
            return 'DEFAULT CURRENT_TIMESTAMP' . ((int) $type->fraction > 0 ? '(' . $type->fraction . ')' : '');
        }

        $blob = self::isBlob($type);

        return 'DEFAULT ' . ($isLiteral && !$blob ? $value : '(' . $value . ')');
    }

    protected function checkKeyType(ColumnType $type, string $column): void
    {
        if (self::isBlob($type)) {
            throw new PlacementException(
                PlacementError::FeatureNotSupported,
                sprintf('MySQL cannot build a key on "%s" (TEXT, BLOB or JSON) without a prefix length: make it varchar(n).', $column),
            );
        }
    }

    protected function supports(DdlFeature $feature): bool
    {
        return match ($feature) {
            DdlFeature::CheckConstraints => $this->spelling->atLeast('8.0.16'),
            DdlFeature::DropConstraintByName => $this->spelling->atLeast('8.0.19'),
            DdlFeature::RenameWithOtherChanges, DdlFeature::IndexesOfTable => true,
            DdlFeature::MaterializedViews, DdlFeature::Cascade, DdlFeature::IndexIfExists, DdlFeature::PartialIndexes, DdlFeature::IndexNullsOrder,
            DdlFeature::ReplaceMaterializedView, DdlFeature::SetDefaultAction, DdlFeature::DropSchemaRestrict => false,
        };
    }

    protected function truncate(array $tables, bool $restartIdentity, bool $cascade): array
    {
        if (!$restartIdentity) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'MySQL always restarts AUTO_INCREMENT on TRUNCATE.');
        }

        if ($cascade) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'TRUNCATE … CASCADE.');
        }

        // one table each: MySQL's takes no list
        return array_map(static fn (string $t): string => 'TRUNCATE TABLE ' . $t, $tables);
    }

    protected function place(ColumnChange $change): string
    {
        return $change->first ? ' FIRST' : ($change->after === null ? '' : ' AFTER ' . $this->spelling->quote($change->after));
    }

    protected function withoutData(string $query): string
    {
        return 'SELECT * FROM (' . $query . ') AS `q` LIMIT 0';
    }

    /** A collation stands after its character set there. */
    protected function parameterType(ColumnType $type): string
    {
        return str_replace(' COLLATE ', ' CHARACTER SET utf8mb4 COLLATE ', $this->columnType($type));
    }

    protected function routineWriter(\Closure $expression, \Closure $query, \Closure $type): RoutineWriter
    {
        return new MySqlRoutine($this->spelling, $expression, $query, $type);
    }

    protected function functionTraits(FunctionBody $body): string
    {
        return match (true) {
            $body->reads => 'READS SQL DATA',
            $body->random, $body->now => 'NOT DETERMINISTIC NO SQL',
            default => 'DETERMINISTIC',
        };
    }

    /** No OR REPLACE for functions: the old one dropped. */
    protected function functionWritten(string $name, string $rest, bool $orReplace): array
    {
        return [...($orReplace ? ["DROP FUNCTION IF EXISTS $name"] : []), "CREATE FUNCTION $name $rest"];
    }

    /** A parameter wins over a column of its name, and all our columns say their table. */
    protected function argumentPath(string $function, string $parameter, bool $among): array
    {
        return [$parameter];
    }

    protected function like(string $table): string
    {
        return 'LIKE ' . $table;
    }

    /** InnoDB builds an index beside the writes; LOCK = NONE refuses one it cannot build so. */
    protected function concurrently(array $statements): array
    {
        return array_map(static fn (string $s): string => str_starts_with($s, 'CREATE ') ? $s . ' LOCK = NONE' : $s, $statements);
    }

    /**
     * MySQL changes the default by itself, and all else by writing the column anew: from what SHOW CREATE TABLE says of
     * it, or from the table's description. All that is changed in a column is one clause.
     */
    protected function columnChanges(AlterTable $statement): array
    {
        $changes = [];
        $of = [];

        foreach ($statement->getChanges() as $change) {
            if (!($change[2] ?? null) instanceof ColumnChange) {
                $changes[] = $change;
                continue;
            }

            $name = (string) $change[1];
            $of[$name] ??= count($changes);
            $before = $changes[$of[$name]][2] ?? null;
            $changes[$of[$name]] = ['changeColumn', $name, $before instanceof ColumnChange ? $before->with($change[2]) : $change[2]];
        }

        $renamed = [];

        foreach ($changes as $i => $change) {
            if ($change[0] === 'renameColumn') {
                $renamed[(string) $change[1]] = [$i, (string) $change[2]];
            }
        }

        foreach ($changes as $i => $change) {
            $name = (string) ($change[1] instanceof \EugeneErg\Preparer\Schema\Constraint ? '' : $change[1]);
            [$at, $to] = $renamed[$name] ?? [null, null];

            if (isset($of[$name]) && $of[$name] === $i) {
                assert($change[2] instanceof ColumnChange);
                $changes[$i] = $this->rewritten($statement, $name, $change[2], $to);
            } elseif ($change[0] === 'alterColumn' && $to !== null) {
                $changes[$i][4] = $to;
            } else {
                continue;
            }

            // a new name goes with the new definition, CHANGE COLUMN a b …: one statement, done as a whole or not at all
            if ($at !== null && $changes[$i][0] !== 'changeColumn') {
                unset($changes[$at]);
            }
        }

        return array_values($changes);
    }

    /** @return non-empty-list<mixed> */
    private function rewritten(AlterTable $statement, string $name, ColumnChange $change, ?string $to): array
    {
        $table = $statement->table;
        $quoted = $this->spelling->quote($name);
        $written = $statement->getWritten() === null ? null : MySqlColumnText::of($statement->getWritten(), $quoted);

        if ($change->onlyDefault() && ($to === null || $written === null) && !($change->default instanceof Literal && $written?->takesNoLiteral() === true)) {
            return ['changeColumn', $name, $change];
        }

        $old = $table->getColumns()[$name] ?? null;

        if ($written === null) {
            return $old !== null
                ? ['alterColumn', $name, $change->applied($old), $change, $to ?? $name]
                : throw new PlacementException(PlacementError::FeatureNotSupported, sprintf(
                    'MySQL writes a column anew to change its type or NOT NULL, and "%s" is not known here: run the statement by Connection, which reads it from the database, or describe the table (docs/ddl.md).',
                    $name,
                ));
        }

        $check = $table->getName() . '_' . $name . '_type';
        $newCheck = $table->getName() . '_' . ($to ?? $name) . '_type';
        $newName = $this->spelling->quote($to ?? $name);
        $type = $change->type === null ? null : (new Table($table->getName(), $table->getSchema(), [$name => Column::of($change->type)]))->getColumns()[$name]->type;
        $range = $type === null ? null : $this->typeCheck($type, $newName);
        $before = $type !== null && str_contains((string) $statement->getWritten(), 'CONSTRAINT ' . $this->spelling->quote($check) . ' ')
            ? $this->dropConstraint($check, $table->getName()) . ', '
            : '';
        $default = $change->default === null ? null : ($change->default instanceof Now
            ? 'DEFAULT CURRENT_TIMESTAMP' . $written->fraction($type === null ? null : $this->columnType($type))
            : $this->defaultClause($this->expression($change->default, $table), $change->default instanceof Literal && !$written->takesNoLiteral(), false, $type ?? ColumnType::raw('unknown')));

        return ['written', $name, $before . ($to === null ? 'MODIFY COLUMN ' : 'CHANGE COLUMN ' . $quoted . ' ') . $written->write($newName, $type === null ? null : $this->columnType($type), $change->nullable, $default, $change->dropsDefault) . $this->place($change)
            . ($range === null ? '' : ', ADD CONSTRAINT ' . $this->spelling->quote($newCheck) . ' CHECK (' . $range . ')')];
    }

    /** CREATE UNIQUE INDEX i ON t (a) → UNIQUE INDEX i (a), after ADD in ALTER TABLE; DROP INDEX i ON t → DROP INDEX i. */
    protected function indexClause(string $statement, string $table): string
    {
        if (str_starts_with($statement, 'DROP ')) {
            return substr($statement, 0, -strlen(' ON ' . $table));
        }

        $on = ' ON ' . $table . ' ';
        $at = strpos($statement, $on);

        return $at === false ? throw new \LogicException('Not of this table: ' . $statement) : substr($statement, strlen('CREATE '), $at - strlen('CREATE ')) . ' ' . substr($statement, $at + strlen($on));
    }

    protected function renameIndex(string $from, string $to, ?string $schema): string
    {
        return 'RENAME INDEX ' . $from . ' TO ' . $to;
    }

    protected function dropIndex(string $index, string $table, ?string $schema, bool $ifExists): string
    {
        if ($ifExists) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'DROP INDEX IF EXISTS.');
        }

        return 'DROP INDEX ' . $this->spelling->quote($index) . ' ON ' . $table;
    }

    protected function dropConstraint(Constraint|string $constraint, string $table): string
    {
        if (is_string($constraint)) {
            if (!$this->supports(DdlFeature::DropConstraintByName)) {
                throw new PlacementException(PlacementError::FeatureNotSupported, 'DROP CONSTRAINT by name before MySQL 8.0.19: give the constraint itself.');
            }

            return 'DROP CONSTRAINT ' . $this->spelling->quote($constraint);
        }

        $name = $this->spelling->quote($constraint->nameIn($table));

        return match ($constraint->kind) {
            ConstraintKind::PrimaryKey => 'DROP PRIMARY KEY',
            ConstraintKind::Unique => 'DROP INDEX ' . $name,
            ConstraintKind::ForeignKey => 'DROP FOREIGN KEY ' . $name,
            ConstraintKind::Check => 'DROP CHECK ' . $name,
        };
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
    protected function alterColumn(string $column, string $definition, string $type, bool $nullable, ?string $default, ?string $generated, ?string $was): array
    {
        return [(str_starts_with($definition, $column . ' ') ? 'MODIFY COLUMN ' : 'CHANGE COLUMN ' . $column . ' ') . $definition];
    }

    /** Qualified, or MySQL would move the table into the default database. */
    protected function renameTo(string $name, ?string $schema): string
    {
        return ($schema === null ? '' : $this->spelling->quote($schema) . '.') . $this->spelling->quote($name);
    }

    /** LONGTEXT, LONGBLOB, JSON: no plain default, no key without a prefix. */
    private static function isBlob(ColumnType $type): bool
    {
        return $type->kind === TypeKind::Json
            || ($type->kind === TypeKind::String && ($type->length === null || $type->bytes !== null))
            || ($type->kind === TypeKind::Bytes && ($type->length === null || (!$type->fixed && in_array($type->length, self::SIZES, true))));
    }
}
