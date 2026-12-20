<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

use EugeneErg\Preparer\Enum\SqlType;
use InvalidArgumentException;

/**
 * A column type: a kind and its options, with the same meaning in every dialect (docs/ddl.md).
 *
 *     ColumnType::integer(bytes: 1, unsigned: true)   // 0…255: TINYINT UNSIGNED, or smallint + CHECK
 *     ColumnType::string(255)->caseInsensitive()      // varchar(255) …_ci, or citext + CHECK length
 *     ColumnType::dateTime(timeZone: true)            // timestamptz / TIMESTAMP(6)
 *
 * Options that change behaviour (case, accents, sign, time zone) are made alike in every dialect, or
 * refused (E15). Options that only limit (bytes, length, fractions) take the nearest type of a dialect
 * and, where it is wider, a CHECK named <table>_<column>_type.
 */
final readonly class ColumnType
{
    private function __construct(
        public TypeKind $kind,
        /** Integer: 1, 2, 3, 4 or 8; Float: 4 or 8. */
        public ?int $bytes = null,
        public bool $unsigned = false,
        /** String, Bytes: the most characters or bytes; null — no limit. */
        public ?int $length = null,
        /** String, Bytes: always $length (char(n), binary(n)). */
        public bool $fixed = false,
        public ?int $precision = null,
        public ?int $scale = null,
        public bool $caseInsensitive = false,
        public bool $accentInsensitive = false,
        /** DateTime, Time: a moment in time, shown in the session's zone. */
        public bool $timeZone = false,
        /** DateTime, Time: digits of a second kept, 0…6. */
        public ?int $fraction = null,
        public ?string $raw = null,
        public SqlType $rawSqlType = SqlType::Unknown,
        /** @var list<string> Enum: the values, in their order */
        public array $values = [],
        /** Json: the text kept as written — spaces, key order, repeated keys (PostgreSQL's json). */
        public bool $verbatim = false,
        /** Array: the type of its elements; $length is then the most elements, null — no limit. */
        public ?ColumnType $element = null,
        /** Array of arrays: kept as PostgreSQL's own matrix — T[] of two dimensions, rows of one length. */
        public bool $matrix = false,
        /** Enum: the schema of its type of the database (PostgreSQL's CREATE TYPE … AS ENUM; the name is $raw). */
        public ?string $typeSchema = null,
    ) {
    }

    /** A whole number of 1, 2, 3, 4 or 8 bytes; unsigned doubles the top and forbids below zero. */
    public static function integer(int $bytes = 4, bool $unsigned = false): self
    {
        if (!in_array($bytes, [1, 2, 3, 4, 8], true)) {
            throw new InvalidArgumentException('An integer has 1, 2, 3, 4 or 8 bytes.');
        }

        return new self(TypeKind::Integer, bytes: $bytes, unsigned: $unsigned);
    }

    public static function smallInt(): self
    {
        return self::integer(2);
    }

    public static function bigInt(): self
    {
        return self::integer(8);
    }

    public static function decimal(int $precision, int $scale = 0): self
    {
        return new self(TypeKind::Decimal, precision: $precision, scale: $scale);
    }

    /**
     * A decimal of no set digits: PostgreSQL's numeric, MySQL's widest DECIMAL(65, 30); as elements of arrays
     * and ranges of the string syntax. Read back without zeros after the point, in every database.
     */
    public static function numeric(): self
    {
        return self::decimal(65, 30);
    }

    /** Whether this is the decimal of no set digits: numeric(). */
    public function unscaled(): bool
    {
        return $this->kind === TypeKind::Decimal && $this->precision === 65 && $this->scale === 30;
    }

    /** Floating point of 4 or 8 bytes. */
    public static function float(int $bytes = 8): self
    {
        if (!in_array($bytes, [4, 8], true)) {
            throw new InvalidArgumentException('A float has 4 or 8 bytes.');
        }

        return new self(TypeKind::Float, bytes: $bytes);
    }

    public static function real(): self
    {
        return self::float(4);
    }

    public static function double(): self
    {
        return self::float(8);
    }

    /**
     * Text of at most $length characters, any length without it; $fixed: always $length (char).
     * $bytes: at most so many bytes instead (MySQL's TINYTEXT 255, TEXT 65535, MEDIUMTEXT 16777215).
     */
    public static function string(?int $length = null, bool $fixed = false, ?int $bytes = null): self
    {
        if ($fixed && $length === null) {
            throw new InvalidArgumentException('A fixed string has a length.');
        }

        if ($bytes !== null && ($length !== null || $bytes < 1)) {
            throw new InvalidArgumentException('A string is limited in characters or in bytes, not both.');
        }

        return new self(TypeKind::String, bytes: $bytes, length: $length, fixed: $fixed);
    }

    public static function varchar(int $length): self
    {
        return self::string($length);
    }

    public static function char(int $length): self
    {
        return self::string($length, true);
    }

    public static function text(): self
    {
        return self::string();
    }

    public static function boolean(): self
    {
        return new self(TypeKind::Boolean);
    }

    public static function date(): self
    {
        return new self(TypeKind::Date);
    }

    /** A time of day; $timeZone — with an offset (PostgreSQL only). */
    public static function time(int $fraction = 0, bool $timeZone = false): self
    {
        return new self(TypeKind::Time, timeZone: $timeZone, fraction: self::fraction($fraction));
    }

    /**
     * Date and time; $timeZone: a moment in time. Microseconds by default, as PHP's DateTime has them
     * (MySQL's DATETIME alone would drop them).
     */
    public static function dateTime(bool $timeZone = false, int $fraction = 6): self
    {
        return new self(TypeKind::DateTime, timeZone: $timeZone, fraction: self::fraction($fraction));
    }

    public static function timestamp(): self
    {
        return self::dateTime();
    }

    public static function timestampTz(): self
    {
        return self::dateTime(true);
    }

    /** Bytes, at most $length of them, or exactly $length when $fixed. */
    public static function bytes(?int $length = null, bool $fixed = false): self
    {
        if ($fixed && $length === null) {
            throw new InvalidArgumentException('Fixed bytes have a length.');
        }

        return new self(TypeKind::Bytes, length: $length, fixed: $fixed);
    }

    public static function binary(): self
    {
        return self::bytes();
    }

    public static function year(): self
    {
        return new self(TypeKind::Year);
    }

    /**
     * One of $values. Sorted in their order, compared and aggregated as text, as MySQL does.
     *
     * @param non-empty-list<string> $values
     */
    public static function enum(array $values): self
    {
        if (count(array_unique($values)) !== count($values)) {
            throw new InvalidArgumentException('An enum has each value once.');
        }

        return new self(TypeKind::Enum, values: $values);
    }

    /** The enum's type of the database by name: read from the schema, or given by its table (<table>_<column>). */
    public function named(string $name, ?string $schema = null): self
    {
        return in_array($this->kind, [TypeKind::Enum, TypeKind::Set], true) ? $this->with(raw: $name, typeSchema: $schema) : throw new InvalidArgumentException('Only an enum or a set has a type of its own.');
    }

    /** JSON, normalized (jsonb, MySQL's JSON); $verbatim keeps the text as written (json, MySQL LONGTEXT + CHECK). */
    public static function json(bool $verbatim = false): self
    {
        return new self(TypeKind::Json, verbatim: $verbatim);
    }

    /** An interval of whole months (INTERVAL YEAR TO MONTH): a DateInterval of y and m in PHP. */
    public static function months(): self
    {
        return new self(TypeKind::Months);
    }

    /** An interval to the microsecond, a day of 24 hours (INTERVAL DAY TO SECOND): a DateInterval of d, h, i, s, f in PHP. */
    public static function duration(): self
    {
        return new self(TypeKind::Duration);
    }

    /** Months and time at once (docs/intervals.md): any DateInterval in PHP. */
    public static function interval(): self
    {
        return new self(TypeKind::Interval);
    }

    /**
     * A list of values of $element, at most $max of them (the standard's T ARRAY[n], docs/arrays.md):
     * T[] in PostgreSQL, JSON in MySQL; a PHP list. Its elements may be arrays (an array of arrays, the
     * standard's T ARRAY ARRAY: jsonb in PostgreSQL), else, for now, integers, decimals, floats, booleans and
     * strings without options.
     */
    public static function array(self $element, ?int $max = null): self
    {
        $supported = match ($element->kind) {
            TypeKind::Integer => in_array($element->bytes, [2, 4, 8], true) && !$element->unsigned,
            TypeKind::Decimal, TypeKind::Float, TypeKind::Boolean, TypeKind::Array, TypeKind::Date, TypeKind::Uuid => true, // an array of arrays: T ARRAY ARRAY
            TypeKind::Time => !$element->timeZone, // a time of day with a zone: MySQL has none
            TypeKind::Months, TypeKind::Duration, TypeKind::Interval => true,
            TypeKind::DateTime => true,
            TypeKind::String => !$element->fixed && $element->bytes === null && !$element->caseInsensitive && !$element->accentInsensitive,
            // of the database's own enum in PostgreSQL (docs/ddl.md, Т1): its values in the list's order
            TypeKind::Enum => !$element->caseInsensitive,
            default => false,
        };

        if (!$supported) {
            throw new InvalidArgumentException('An array holds, for now, integers of 2, 4 or 8 bytes, decimals, floats, booleans, strings without options, enums, dates, timestamps, times of day without a zone, intervals and uuids (docs/arrays.md).');
        }

        if ($max !== null && $max < 0) {
            throw new InvalidArgumentException('An array holds at least 0 elements.');
        }

        return new self(TypeKind::Array, length: $max, element: $element);
    }

    /**
     * A range of $element (docs/ranges.md): of integers (int4range, int8range), decimals (numrange), dates
     * (daterange), timestamps (tsrange) or moments (tstzrange); in MySQL a JSON value of ours.
     */
    public static function rangeOf(self $element): self
    {
        $ok = match ($element->kind) {
            TypeKind::Integer => in_array($element->bytes, [2, 4, 8], true) && !$element->unsigned,
            TypeKind::Decimal, TypeKind::Date, TypeKind::DateTime => true,
            default => false,
        };

        if (!$ok) {
            throw new InvalidArgumentException('A range is of integers, decimals, dates or timestamps — as PostgreSQL\'s range types (docs/ranges.md).');
        }

        return new self(TypeKind::Range, element: $element);
    }

    /** A multirange: ranges of these ends, apart (docs/ranges.md) — PostgreSQL's multirange types. */
    public static function multirangeOf(self $element): self
    {
        return new self(TypeKind::MultiRange, element: self::rangeOf($element)->element);
    }

    /**
     * An array of arrays kept as PostgreSQL's matrix (docs/arrays.md): T[] of two dimensions, as tables not
     * made by us may hold. Read, it is an array of arrays; written, its rows must be of one length, none
     * NULL or empty. $rows: the most rows. PostgreSQL only.
     */
    public static function matrix(self $element, ?int $rows = null): self
    {
        if ($element->kind === TypeKind::Array) {
            throw new InvalidArgumentException('A matrix holds values, not arrays: of two dimensions, for now (docs/arrays.md).');
        }

        $array = self::array(self::array($element), $rows);

        return new self(TypeKind::Array, length: $array->length, element: $array->element, matrix: true);
    }

    /** $length bits, 1…64: an integer in PHP and in queries. */
    public static function bits(int $length): self
    {
        return $length >= 1 && $length <= 64 ? new self(TypeKind::Bits, length: $length) : throw new InvalidArgumentException('From 1 to 64 bits.');
    }

    /** An amount with 2 decimals; a numeric string in PHP, as decimal(19, 2) is. */
    public static function money(): self
    {
        return new self(TypeKind::Money);
    }

    /**
     * Some of a list of values (docs/set.md): MySQL's SET; PostgreSQL has none — an array of its own enum
     * (<table>_<column>[]). Each value once, in the list's order; up to 64, none with a comma.
     *
     * @param non-empty-list<string> $values
     */
    public static function set(array $values): self
    {
        if (count(array_unique($values)) !== count($values) || count($values) > 64 || array_filter($values, static fn (string $v): bool => str_contains($v, ',')) !== []) {
            throw new InvalidArgumentException('A set has up to 64 values, each once, none with a comma.');
        }

        return new self(TypeKind::Set, values: $values);
    }

    /**
     * A network address (docs/inet.md): IPv4 or IPv6, with a mask or without — PostgreSQL's inet; in
     * MySQL VARBINARY(17), the address's bytes and the mask's.
     */
    public static function inet(): self
    {
        return new self(TypeKind::Inet);
    }

    /** A network (docs/inet.md): an address whose bits past the mask are zero — PostgreSQL's cidr. */
    public static function cidr(): self
    {
        return new self(TypeKind::Cidr);
    }

    /**
     * A MAC address of 6 bytes (macaddr) or 8 (macaddr8, EUI-64); any of PostgreSQL's spellings goes in,
     * 08:00:2b:01:02:03 comes out — of 8, a 6-byte one gets ff:fe in its middle, as PostgreSQL does.
     */
    public static function macaddr(int $bytes = 6): self
    {
        return in_array($bytes, [6, 8], true) ? new self(TypeKind::Macaddr, bytes: $bytes) : throw new InvalidArgumentException('A MAC address has 6 or 8 bytes.');
    }

    /**
     * The same kind kept as the database's own type $name (docs/ddl.md, Т1): a column of PostgreSQL's oid,
     * name, regclass, pg_lsn… read from a database — an integer or a string in queries, written back as
     * $name. Not made by the library: such a type is the database's, not one for data of its own.
     */
    public function native(string $name): self
    {
        return in_array($this->kind, [TypeKind::Integer, TypeKind::String], true) ? $this->with(raw: $name) : throw new InvalidArgumentException('Only an integer or a string is kept as a type of the database.');
    }

    public static function uuid(): self
    {
        return new self(TypeKind::Uuid);
    }

    /** A type the user made in the database (CREATE TYPE, a domain, an extension's), by its name. */
    public static function raw(string $type, SqlType $sqlType = SqlType::Unknown): self
    {
        return new self(TypeKind::Raw, raw: $type, rawSqlType: $sqlType);
    }

    /** The same type with its limits changed — how a dialect folds a range CHECK back into the type. */
    public function limited(?int $bytes = null, ?bool $unsigned = null, ?int $length = null, ?bool $fixed = null): self
    {
        if ($this->kind === TypeKind::String && $bytes !== null) {
            return $this->with(bytes: $bytes, length: null, fixed: false);
        }

        return $this->with(
            bytes: $bytes ?? $this->bytes,
            unsigned: $unsigned ?? $this->unsigned,
            length: $length ?? $this->length,
            fixed: $fixed ?? $this->fixed,
        );
    }

    /** 'a' = 'A' in comparisons, sorting and keys, in every dialect. */
    public function caseInsensitive(bool $insensitive = true): self
    {
        return $this->with(caseInsensitive: $this->strings($insensitive));
    }

    /** 'e' = 'é' in comparisons, sorting and keys. */
    public function accentInsensitive(bool $insensitive = true): self
    {
        return $this->with(accentInsensitive: $this->strings($insensitive));
    }

    /** How values of this column behave in queries and come back to PHP. */
    public function sqlType(): SqlType
    {
        return match ($this->kind) {
            // 8 bytes unsigned is past PHP's int: a numeric string
            TypeKind::Integer => $this->bytes === 8 && $this->unsigned ? SqlType::Numeric : SqlType::Integer,
            TypeKind::Decimal => SqlType::Numeric,
            TypeKind::Float => SqlType::Float,
            TypeKind::Json => SqlType::Json,
            TypeKind::Months => SqlType::Months,
            TypeKind::Duration => SqlType::Duration,
            TypeKind::Interval => SqlType::Interval,
            TypeKind::Array => SqlType::Array,
            TypeKind::Range => SqlType::Range,
            TypeKind::MultiRange => SqlType::MultiRange,
            TypeKind::Inet, TypeKind::Cidr => SqlType::Inet,
            TypeKind::Set => SqlType::Set,
            TypeKind::String, TypeKind::Uuid, TypeKind::Bytes, TypeKind::Time, TypeKind::Enum => SqlType::String,
            TypeKind::Year, TypeKind::Bits => SqlType::Integer,
            TypeKind::Money => SqlType::Numeric,
            TypeKind::Macaddr => SqlType::String,
            TypeKind::Boolean => SqlType::Boolean,
            TypeKind::Date, TypeKind::DateTime => SqlType::DateTime,
            TypeKind::Raw => $this->rawSqlType,
        };
    }

    /** @return array{int|string, int|string} the least and the most an integer holds */
    public function range(): array
    {
        $bits = 8 * (int) $this->bytes;

        if ($this->unsigned) {
            return [0, $bits === 64 ? '18446744073709551615' : (1 << $bits) - 1];
        }

        return $bits === 64 ? [PHP_INT_MIN, PHP_INT_MAX] : [-(1 << ($bits - 1)), (1 << ($bits - 1)) - 1];
    }

    private function strings(bool $value): bool
    {
        return in_array($this->kind, [TypeKind::String, TypeKind::Enum], true) ? $value : throw new InvalidArgumentException('Case and accents are options of strings.');
    }

    private static function fraction(int $digits): int
    {
        return $digits >= 0 && $digits <= 6 ? $digits : throw new InvalidArgumentException('From 0 to 6 digits of a second.');
    }

    private function with(mixed ...$changes): self
    {
        $values = get_object_vars($this);

        foreach ($changes as $name => $value) {
            $values[$name] = $value;
        }

        return new self(...$values);
    }
}
