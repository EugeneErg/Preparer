<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Expression\DateFormat;
use EugeneErg\Preparer\Expression\Function\AtTimeZone;

/**
 * Time zones and dates as text (docs/functions.md).
 *
 * @internal
 */
final class PostgresZones
{
    /** @param string|null $zone its SQL where it is a value of the query */
    public static function at(AtTimeZone $of, string $value, ?string $zone): string
    {
        // a date alone would be a moment of the session's zone
        $value = $of->moment ? "CAST($value AS timestamp)" : "($value)";

        // a text '+03:00' is of POSIX there: three hours west. An interval is east, as everywhere
        $at = match (true) {
            $of->zone === null => static fn (string $x): string => "CASE WHEN $zone ~ '^[+-]' THEN $x AT TIME ZONE CAST($zone AS interval) ELSE $x AT TIME ZONE $zone END",
            in_array($of->zone[0], ['+', '-'], true) => static fn (string $x): string => "$x AT TIME ZONE INTERVAL '{$of->zone}' HOUR TO MINUTE",
            default => static fn (string $x): string => "$x AT TIME ZONE '{$of->zone}'",
        };

        if (!$of->moment || $of->zone !== null && in_array($of->zone[0], ['+', '-'], true)) {
            return '(' . $at($value) . ')';
        }

        // the hour clocks jump over in spring: moved on there without a word
        return 'CASE WHEN (' . $at('(' . $at($value) . ')') . ") <> $value THEN CAST('no such time in the zone: ' || CAST($value AS text) AS timestamptz) ELSE " . $at($value) . ' END';
    }

    public static function format(string $value, string $option): string
    {
        $format = implode('', array_map(static fn (array $part): string => match ($part[0]) {
            null => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $part[1]) . '"',
            'FF3' => 'MS',
            'FF6' => 'US',
            default => $part[0],
        }, DateFormat::parts($option)));

        return "TO_CHAR($value, " . (str_contains($format, '\\') ? 'E' . str_replace('\\', '\\\\', self::quoted($format)) : self::quoted($format)) . ')';
    }

    /** @param \Closure(string): string $quote */
    public static function read(string $text, string $option, \Closure $quote): string
    {
        $text = "CAST($text AS text)";
        $by = DateReading::by($option, '$', '\\');
        $pattern = $quote($by->pattern);
        $of = static fn (string $what): string => "REGEXP_REPLACE($text, $pattern, " . $quote($what) . ')';
        $century = $by->group('YY') === null ? '' : 'CASE WHEN ' . $of($by->group('YY')) . " >= '70' THEN '19' ELSE '20' END || ";
        $hours = $by->group('HH12') === null || $by->group('AM') === null ? '' : ' + (CAST(' . $of($by->group('HH12')) . ' AS integer) % 12 + CASE WHEN UPPER(' . $of($by->group('AM')) . ") = 'PM' THEN 12 ELSE 0 END) * INTERVAL '1 hour'";

        return "CASE WHEN $text ~ $pattern THEN CAST($century{$of($by->text())} AS timestamp)$hours WHEN $text IS NOT NULL THEN CAST('not a date by the format: ' || $text AS timestamp) END";
    }

    private static function quoted(string $text): string
    {
        return "'" . str_replace("'", "''", $text) . "'";
    }
}
