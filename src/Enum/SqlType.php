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
    /** An interval of the standard's year-month family: whole months in queries, a DateInterval (y, m) in PHP. */
    case Months = 'months';
    /** An interval of the day-time family: microseconds in queries (a day is 24 hours), a DateInterval (d, h, i, s, f) in PHP. */
    case Duration = 'duration';
    /** Months and time at once (docs/intervals.md): months · 10²⁰ + microseconds in queries, a DateInterval in PHP. */
    case Interval = 'interval';
    /** A list of values of one type (docs/arrays.md); the element type travels as ArrayOf. A PHP list. */
    case Array = 'array';
    case Range = 'range';
    case MultiRange = 'multirange';
    case Inet = 'inet';
    case Set = 'set';
    case TextVector = 'tsvector';
    case Geometry = 'geometry';
    /** A point of a plane, of a column geometry('Point', 0): PostgreSQL's own point (docs/ddl.md, Т2). */
    case Point = 'point';
    /** One outline without holes: PostgreSQL's polygon (docs/geometry.md). */
    case SolidPolygon = 'polygon';
    /** A column written in the string syntax without a type ({$t}.col): fine until a type is required (E14). */
    case Unknown = 'unknown';

    public static function ofValue(int|float|string|bool|\DateTimeInterface|\DateInterval $value): self
    {
        return match (true) {
            $value instanceof \DateInterval => \EugeneErg\Preparer\Database\Intervals::of($value)[0],
            $value instanceof \DateTimeInterface => self::DateTime,
            is_int($value) => self::Integer,
            is_float($value) => self::Numeric,
            is_bool($value) => self::Boolean,
            default => self::String,
        };
    }
}
