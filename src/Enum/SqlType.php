<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Enum;

enum SqlType: string
{
    case Integer = 'integer';
    case Numeric = 'numeric';
    /** Binary floating point: comes back as a PHP float. */
    case Float = 'float';
    case String = 'string';
    case Boolean = 'boolean';
    case DateTime = 'datetime';
    /** json / jsonb in PostgreSQL, JSON in MySQL: a value read as JSON in queries, its text in PHP. */
    case Json = 'json';
    /** A column written in the string syntax without a type ({$t}.col): fine until a type is required (E14). */
    case Unknown = 'unknown';

    public static function ofValue(int|float|string|bool|\DateTimeInterface $value): self
    {
        return match (true) {
            $value instanceof \DateTimeInterface => self::DateTime,
            is_int($value) => self::Integer,
            is_float($value) => self::Numeric,
            is_bool($value) => self::Boolean,
            default => self::String,
        };
    }
}
