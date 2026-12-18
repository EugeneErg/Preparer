<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

use EugeneErg\Preparer\Enum\SqlType;

/**
 * A column type with the same meaning in every dialect; each dialect spells it (docs/ddl.md).
 * Where a dialect has no such type, the closest that keeps the meaning is used (uuid → CHAR(36) in MySQL);
 * raw() is a type of one dialect, written as given.
 */
final readonly class ColumnType
{
    private function __construct(
        public TypeKind $kind,
        public ?int $length = null,
        public ?int $precision = null,
        public ?int $scale = null,
        public ?string $raw = null,
        public SqlType $rawSqlType = SqlType::Unknown,
    ) {
    }

    public static function smallInt(): self
    {
        return new self(TypeKind::SmallInt);
    }

    public static function integer(): self
    {
        return new self(TypeKind::Integer);
    }

    public static function bigInt(): self
    {
        return new self(TypeKind::BigInt);
    }

    public static function decimal(int $precision, int $scale = 0): self
    {
        return new self(TypeKind::Decimal, precision: $precision, scale: $scale);
    }

    /** 4-byte floating point. */
    public static function real(): self
    {
        return new self(TypeKind::Real);
    }

    /** 8-byte floating point. */
    public static function double(): self
    {
        return new self(TypeKind::Double);
    }

    public static function varchar(int $length): self
    {
        return new self(TypeKind::Varchar, length: $length);
    }

    public static function char(int $length): self
    {
        return new self(TypeKind::Char, length: $length);
    }

    /** Text of any length (MySQL: LONGTEXT — its TEXT stops at 64 KB). */
    public static function text(): self
    {
        return new self(TypeKind::Text);
    }

    public static function boolean(): self
    {
        return new self(TypeKind::Boolean);
    }

    public static function date(): self
    {
        return new self(TypeKind::Date);
    }

    public static function time(): self
    {
        return new self(TypeKind::Time);
    }

    /** Date and time without a time zone. */
    public static function timestamp(): self
    {
        return new self(TypeKind::Timestamp);
    }

    /** A moment in time (PostgreSQL timestamptz; MySQL TIMESTAMP, kept in UTC). */
    public static function timestampTz(): self
    {
        return new self(TypeKind::TimestampTz);
    }

    public static function json(): self
    {
        return new self(TypeKind::Json);
    }

    public static function uuid(): self
    {
        return new self(TypeKind::Uuid);
    }

    public static function binary(): self
    {
        return new self(TypeKind::Binary);
    }

    /** A type of one dialect, written as given: 'tsvector', 'MEDIUMTEXT'. */
    public static function raw(string $type, SqlType $sqlType = SqlType::Unknown): self
    {
        return new self(TypeKind::Raw, raw: $type, rawSqlType: $sqlType);
    }

    /** How values of this column behave in queries and come back to PHP. */
    public function sqlType(): SqlType
    {
        return match ($this->kind) {
            TypeKind::SmallInt, TypeKind::Integer, TypeKind::BigInt => SqlType::Integer,
            TypeKind::Decimal => SqlType::Numeric,
            TypeKind::Real, TypeKind::Double => SqlType::Float,
            TypeKind::Varchar, TypeKind::Char, TypeKind::Text, TypeKind::Json, TypeKind::Uuid, TypeKind::Binary, TypeKind::Time => SqlType::String,
            TypeKind::Boolean => SqlType::Boolean,
            TypeKind::Date, TypeKind::Timestamp, TypeKind::TimestampTz => SqlType::DateTime,
            TypeKind::Raw => $this->rawSqlType,
        };
    }
}
