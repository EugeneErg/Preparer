<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Expression\DateFormat;
use EugeneErg\Preparer\Expression\Function\AtTimeZone;

/**
 * Time zones and dates as text (docs/functions.md). CONVERT_TZ gives NULL for a zone it does not know, leaves a time before
 * 1970 as it is, and knows no summer time after 2037: all that fails here.
 *
 * @internal
 */
final class MySqlZones
{
    private const PARTS = [
        'DD' => '%d', 'FMDD' => '%e', 'MM' => '%m', 'FMMM' => '%c', 'YYYY' => '%Y', 'YY' => '%y', 'HH24' => '%H', 'FMHH24' => '%k', 'HH12' => '%h', 'FMHH12' => '%l',
        'MI' => '%i', 'SS' => '%s', 'FF6' => '%f', 'AM' => '%p', 'IW' => '%v', 'IYYY' => '%x',
    ];

    /** @param string|null $zone its SQL where it is a value of the query */
    public static function at(AtTimeZone $of, string $value, ?string $zone): string
    {
        $value = $of->moment ? "CAST($value AS DATETIME(6))" : $value;
        $offset = $of->zone !== null && in_array($of->zone[0], ['+', '-'], true) ? self::seconds($of->zone) : null;
        $zone ??= "'" . $of->zone . "'";
        $fail = static fn (string $why): string => MySqlRefusal::fail("CONCAT('$why: ', $value" . (str_contains($value, '`') ? '' : ', LEFT(RAND(), 0)') . ')', 'DATETIME(6)');
        // by its seconds: the hour the session's clocks go through twice is told apart
        $utc = "(CAST('1970-01-01' AS DATETIME(6)) + INTERVAL (UNIX_TIMESTAMP($value) * 1000000) MICROSECOND)";
        $there = static fn (string $x): string => "CONVERT_TZ($x, '+00:00', $zone)";
        $first = "CONVERT_TZ($value, $zone, '+00:00')";
        $session = static fn (string $x): string => "CONVERT_TZ($x, '+00:00', @@session.time_zone)";
        $known = "WHEN $value NOT BETWEEN '1970-01-02' AND '" . ($offset === null ? '2037-12-31' : '2038-01-17') . "' THEN " . $fail('MySQL knows time zones from 1970 to 2037 only');
        $unknown = $offset === null ? "WHEN $value IS NOT NULL AND $zone IS NOT NULL AND $first IS NULL THEN " . $fail('no such time zone, or the server has no tables of them (mysql_tzinfo_to_sql)') : '';

        return "CASE $known $unknown " . match (true) {
            $offset !== null => 'ELSE ' . ($of->moment ? $session("($value - INTERVAL $offset SECOND)") : "($utc + INTERVAL $offset SECOND)"),
            !$of->moment => 'ELSE ' . $there($utc),
            // the hour clocks jump over in spring; of the hour they go through twice — the second, as in PostgreSQL
            default => "WHEN {$there($first)} <> $value THEN " . $fail('no such time in the zone')
                . " WHEN {$there("($first + INTERVAL 1 HOUR)")} = $value THEN {$session("($first + INTERVAL 1 HOUR)")} ELSE {$session($first)}",
        } . ' END';
    }

    public static function format(string $value, string $option, bool $time = false): string
    {
        $texts = [];
        $format = '';

        foreach (DateFormat::parts($option) as $part) {
            if ($part[0] !== 'FF3') {
                $format .= $part[0] === null ? str_replace('%', '%%', $part[1]) : self::PARTS[$part[0]];

                continue;
            }

            // no milliseconds there
            $texts[] = $format === '' ? null : self::formatted($value, $format, $time);
            $texts[] = 'LEFT(' . self::formatted($value, '%f', $time) . ', 3)';
            $format = '';
        }

        $texts = array_values(array_filter([...$texts, $format === '' ? null : self::formatted($value, $format, $time)]));

        return count($texts) === 1 ? $texts[0] : 'CONCAT(' . implode(', ', $texts) . ')';
    }

    /** @param \Closure(string): string $quote */
    public static function read(string $text, string $option, \Closure $quote): string
    {
        $by = DateReading::by($option, '\\z', '$');
        $pattern = $quote($by->pattern);
        $of = static fn (string $what): string => "REGEXP_REPLACE($text, $pattern, " . $quote($what) . ", 1, 0, 'c')";
        $iso = $by->group('YY') === null ? $of($by->text()) : 'CONCAT(IF(' . $of($by->group('YY')) . " >= '70', '19', '20'), {$of($by->text())})";
        $read = "CAST($iso AS DATETIME(6))";
        $hours = $by->group('HH12') === null || $by->group('AM') === null ? '' : ' + INTERVAL (' . $of($by->group('HH12')) . ' % 12 + IF(UPPER(' . $of($by->group('AM')) . ") = 'PM', 12, 0)) HOUR";

        // February 30 fits the pattern
        return "CASE WHEN $text IS NULL THEN NULL WHEN REGEXP_LIKE($text, $pattern, 'c') AND $read IS NOT NULL THEN $read$hours ELSE "
            . MySqlRefusal::when("CONCAT('not a date by the format: ', LEFT($text, 50))", 'DATETIME(6)') . ' END';
    }

    private static function formatted(string $value, string $format, bool $time): string
    {
        return ($time ? 'TIME' : 'DATE') . "_FORMAT($value, '" . str_replace(['\\', "'"], ['\\\\', "''"], $format) . "')";
    }

    private static function seconds(string $offset): int
    {
        return ($offset[0] === '-' ? -1 : 1) * ((int) substr($offset, 1, 2) * 3600 + (int) substr($offset, 4, 2) * 60);
    }
}
