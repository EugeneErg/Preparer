<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Enum\DatePart;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Enum\SetOperator;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\ConstraintKind;
use EugeneErg\Preparer\Schema\TypeKind;

/** MySQL 8.0. LATERAL needs 8.0.14, VALUES ROW(…) 8.0.19; below that VALUES becomes UNION ALL. */
final class MySqlDialect implements Dialect
{
    public function __construct(private readonly string $version = '8.0.19')
    {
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

    public function placeholder(int $number): string
    {
        return '?';
    }

    public function castType(SqlType $type): string
    {
        if ($type === SqlType::Unknown) {
            throw new PlacementException(PlacementError::TypeUnknown, 'A column of unknown type is cast.');
        }

        return match ($type) {
            SqlType::Integer, SqlType::Boolean => 'SIGNED',
            SqlType::Numeric => 'DECIMAL(65, 30)',
            SqlType::Float => 'DOUBLE',
            SqlType::String => 'CHAR',
            SqlType::DateTime => 'DATETIME',
        };
    }

    public function supportsLateral(): bool
    {
        return version_compare($this->version, '8.0.14', '>=');
    }

    public function supportsJoin(JoinType $type): bool
    {
        return $type !== JoinType::Full;
    }

    public function divide(string $left, string $right): string
    {
        return "$left / $right";
    }

    /** LENGTH counts bytes in MySQL. */
    public function length(string $value): string
    {
        return "CHAR_LENGTH($value)";
    }

    /** CONCAT is NULL if any part is NULL in MySQL. */
    public function concat(array $parts): string
    {
        return 'CONCAT(' . implode(', ', $parts) . ')';
    }

    public function extract(DatePart $part, string $value): string
    {
        return "EXTRACT({$part->value} FROM $value)";
    }

    public function supportsReturning(): bool
    {
        return false;
    }

    public function deleteFrom(string $table, string $alias): string
    {
        return 'DELETE ' . $alias . ' FROM ' . $table . ' AS ' . $alias;
    }

    public function limitOffset(?int $limit, int $offset): string
    {
        if ($offset === 0) {
            return $limit === null ? '' : ' LIMIT ' . $limit;
        }

        // MySQL has no OFFSET without LIMIT; this is the documented "no limit" value.
        return ' LIMIT ' . ($limit ?? '18446744073709551615') . ' OFFSET ' . $offset;
    }

    public function values(array $rows, array $columns): array
    {
        if (version_compare($this->version, '8.0.19', '>=')) {
            return [
                '(VALUES ' . implode(', ', array_map(static fn (array $r): string => 'ROW(' . implode(', ', $r) . ')', $rows)) . ')',
                ' (' . implode(', ', array_map($this->quote(...), $columns)) . ')',
            ];
        }

        $selects = [];

        foreach ($rows as $i => $row) {
            $cells = $i === 0
                ? array_map(fn (string $cell, string $column): string => $cell . ' AS ' . $this->quote($column), $row, $columns)
                : $row;
            $selects[] = 'SELECT ' . implode(', ', $cells);
        }

        return ['(' . implode(' UNION ALL ', $selects) . ')', ''];
    }

    /** Backslashes are escaped too: MySQL reads them as escapes unless NO_BACKSLASH_ESCAPES. */
    public function literal(int|float|string|bool|null $value): string
    {
        return Literals::write($value, static fn (string $s): string => "'" . str_replace(['\\', "'"], ['\\\\', "''"], $s) . "'");
    }

    public function columnType(ColumnType $type): string
    {
        return match ($type->kind) {
            TypeKind::SmallInt => 'SMALLINT',
            TypeKind::Integer => 'INT',
            TypeKind::BigInt => 'BIGINT',
            TypeKind::Decimal => sprintf('DECIMAL(%d, %d)', $type->precision, $type->scale),
            TypeKind::Real => 'FLOAT',
            TypeKind::Double => 'DOUBLE',
            TypeKind::Varchar => sprintf('VARCHAR(%d)', $type->length),
            TypeKind::Char => sprintf('CHAR(%d)', $type->length),
            TypeKind::Text => 'LONGTEXT',
            TypeKind::Boolean => 'BOOLEAN',
            TypeKind::Date => 'DATE',
            TypeKind::Time => 'TIME',
            TypeKind::Timestamp => 'DATETIME',
            TypeKind::TimestampTz => 'TIMESTAMP',
            TypeKind::Json => 'JSON',
            TypeKind::Uuid => 'CHAR(36)',
            TypeKind::Binary => 'LONGBLOB',
            TypeKind::Raw => (string) $type->raw,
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
            return 'DEFAULT CURRENT_TIMESTAMP';
        }

        $blob = in_array($type->kind, [TypeKind::Text, TypeKind::Json, TypeKind::Binary], true);

        return 'DEFAULT ' . ($isLiteral && !$blob ? $value : '(' . $value . ')');
    }

    public function checkKeyType(ColumnType $type, string $column): void
    {
        if (in_array($type->kind, [TypeKind::Text, TypeKind::Json, TypeKind::Binary], true)) {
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
            DdlFeature::MaterializedViews, DdlFeature::Cascade, DdlFeature::IndexIfExists,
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
    public function alterColumn(string $column, string $definition, string $type, bool $nullable, ?string $default): array
    {
        return ['MODIFY COLUMN ' . $definition];
    }

    /** Qualified, or MySQL would move the table into the default database. */
    public function renameTo(string $name, ?string $schema): string
    {
        return ($schema === null ? '' : $this->quote($schema) . '.') . $this->quote($name);
    }

    public function withInsideInsert(): bool
    {
        return true;
    }

    public function supportsSetOperator(SetOperator $operator): bool
    {
        return $operator === SetOperator::Union || version_compare($this->version, '8.0.31', '>=');
    }

    public function nullSafeEquals(string $left, string $right): string
    {
        return "$left <=> $right";
    }

    public function supportsOnConflict(): bool
    {
        return false;
    }

    public function supportsRowAlias(): bool
    {
        return version_compare($this->version, '8.0.19', '>=');
    }

    public function assignsInOrder(): bool
    {
        return true;
    }

    public function supportsLock(LockMode $mode, LockWait $wait): bool
    {
        return in_array($mode, [LockMode::Update, LockMode::Share], true);
    }

    public function computesWithOnce(): bool
    {
        return version_compare($this->version, '8.0.46', '>=');
    }

    public function withMaterialized(bool $once): string
    {
        return '';
    }

    public function random(): string
    {
        return 'RAND()';
    }
}
