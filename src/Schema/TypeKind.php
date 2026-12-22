<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

/**
 * What a value is, by how it behaves in queries. The rest — size, length, case, time zone — are options
 * of the type (ColumnType): an option that changes behaviour is kept alike in every dialect, an option
 * that only limits is met by the nearest type and a CHECK where a dialect lacks it.
 */
enum TypeKind
{
    case Integer;
    case Decimal;
    case Float;
    case String;
    case Boolean;
    case Date;
    case Time;
    case DateTime;
    case Bytes;
    case Json;
    /** An interval of whole months (the standard's YEAR TO MONTH). */
    case Months;
    /** An interval of microseconds, a day of 24 hours (the standard's DAY TO SECOND). */
    case Duration;
    /** Months and time at once (docs/intervals.md). */
    case Interval;
    /** A list of values of one type, the standard's T ARRAY[n] (docs/arrays.md). */
    case Array;
    /** A range of values (docs/ranges.md): $element is what its ends are. */
    case Range;
    case MultiRange;
    case Uuid;
    /** A year, 1901…2155 (and 0, as MySQL keeps it). */
    case Year;
    /** One of a list of strings; sorted in the list's order, compared as text (as MySQL does). */
    case Enum;
    /** Up to 64 bits, an integer in PHP and in queries. */
    case Bits;
    /** An amount with 2 decimals: PostgreSQL's money, MySQL's DECIMAL(19, 2). */
    case Money;
    /** A MAC address, written 08:00:2b:01:02:03 in both. */
    case Macaddr;
    case Inet;
    case Set;
    case Cidr;
    /** PostgreSQL's tsvector: a text's words with their places, for full-text search (docs/search.md). */
    case TextVector;
    /** A figure of SQL/MM Spatial (docs/geometry.md): PostGIS geometry in PostgreSQL, MySQL's own. */
    case Geometry;
    /** A point of a plane: PostgreSQL's own point, POINT SRID 0 in MySQL (docs/geometry.md). */
    case Point;
    /** One outline on a plane, no holes: PostgreSQL's polygon, a checked POLYGON in MySQL (docs/geometry.md). */
    case SolidPolygon;
    /** Points on a plane joined one after another, open or closed: PostgreSQL's path (docs/geometry.md). */
    case Path;
    /** Two points on a plane: PostgreSQL's lseg. */
    case Segment;
    /** A rectangle along the axes on a plane: PostgreSQL's box. */
    case Box;
    /** A centre and a radius on a plane: PostgreSQL's circle. */
    case Circle;
    /** An endless line on a plane: PostgreSQL's line. */
    case Line;
    /** A type the user made (CREATE TYPE, a domain, an extension's), written by its name. */
    case Raw;
}
