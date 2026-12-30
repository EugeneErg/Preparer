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
    /** A time of day, 10:30:00: TimeType. */
    case Time = 'time';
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
    /** A point of a plane: PostgreSQL's own point (docs/geometry.md). */
    case Point = 'point';
    /** One outline without holes: PostgreSQL's polygon (docs/geometry.md). */
    case SolidPolygon = 'polygon';
    /** Points joined one after another, open or closed: PostgreSQL's path. */
    case Path = 'path';
    /** Two points and what is between: PostgreSQL's lseg. */
    case Segment = 'lseg';
    /** A rectangle along the axes: PostgreSQL's box. */
    case Box = 'box';
    case Circle = 'circle';
    /** An endless one. */
    case Line = 'line';
    /** A column written in the string syntax without a type ({$t}.col): fine until a type is required (E14). */
    case Unknown = 'unknown';

    public static function ofValue(int|float|string|bool|\DateTimeInterface|\BackedEnum|\DateInterval $value): self
    {
        return match (true) {
            $value instanceof \BackedEnum => self::ofValue($value->value),
            $value instanceof \DateInterval => \EugeneErg\Preparer\Value\Intervals::of($value)[0],
            $value instanceof \DateTimeInterface => self::DateTime,
            is_int($value) => self::Integer,
            is_float($value) => self::Numeric,
            is_bool($value) => self::Boolean,
            default => self::String,
        };
    }

    /** A figure of any kind (docs/geometry.md). */
    public function isFigure(): bool
    {
        return in_array($this, [self::Geometry, self::Point, self::SolidPolygon, self::Path, self::Segment, self::Box, self::Circle, self::Line], true);
    }

    /** A figure of a plane of PostgreSQL's own kind, a type of its own beside the standard's; Point apart: it has functions of its own. */
    public function isPlaneFigure(): bool
    {
        return in_array($this, [self::SolidPolygon, self::Path, self::Segment, self::Box, self::Circle, self::Line], true);
    }
}
