<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use InvalidArgumentException;

/**
 * How a date is written (docs/functions.md, Dates as text): the letters of PHP's date() in objects, those of the standard's
 * FORMAT in a string, one list of parts for the databases.
 *
 * @internal
 */
final class DateFormat
{
    private const OF_PHP = [
        'd' => 'DD', 'j' => 'FMDD', 'm' => 'MM', 'n' => 'FMMM', 'Y' => 'YYYY', 'y' => 'YY', 'H' => 'HH24', 'G' => 'FMHH24', 'h' => 'HH12', 'g' => 'FMHH12',
        'i' => 'MI', 's' => 'SS', 'v' => 'FF3', 'u' => 'FF6', 'A' => 'AM', 'W' => 'IW', 'o' => 'IYYY',
    ];

    private const PARTS = 'FMDD|FMMM|FMHH24|FMHH12|DD|MM|YYYY|YY|HH24|HH12|MI|SS|FF3|FF6|AM|PM|IW|IYYY';

    /** 'd.m.Y H:i', a letter after \ is itself. */
    public static function ofPhp(string $format): string
    {
        $parts = [];

        for ($i = 0; $i < strlen($format); ++$i) {
            $letter = $format[$i];

            if ($letter === '\\') {
                $parts = self::text($parts, $format[++$i] ?? '\\');
            } elseif (isset(self::OF_PHP[$letter])) {
                $parts[] = [self::OF_PHP[$letter]];
            } elseif (ctype_alpha($letter)) {
                throw new InvalidArgumentException(sprintf(
                    'format(): "%s" is not there, only %s; a letter as it is — "\\%1$s". Names of months and days are of a language: write them in PHP.',
                    $letter,
                    implode(', ', array_keys(self::OF_PHP)),
                ));
            } else {
                $parts = self::text($parts, $letter);
            }
        }

        return self::option($parts);
    }

    /** 'DD.MM.YYYY HH24:MI', a text in "double quotes". */
    public static function ofSql(string $format): string
    {
        $parts = [];

        for ($rest = $format; $rest !== ''; $rest = substr($rest, strlen($m[0]))) {
            if (preg_match('/^(?:(' . self::PARTS . ')|"([^"]*)"|([^A-Za-z0-9"]))/i', $rest, $m) !== 1) {
                throw new InvalidArgumentException(sprintf(
                    'FORMAT: "%s" is not there, only %s; a text stands in "double quotes".',
                    preg_match('/^[A-Za-z0-9]+/', $rest, $word) === 1 ? $word[0] : $rest,
                    str_replace('|', ', ', self::PARTS),
                ));
            }

            $parts = $m[1] !== '' ? [...$parts, [str_replace('PM', 'AM', strtoupper($m[1]))]] : self::text($parts, $m[2] . ($m[3] ?? ''));
        }

        return self::option($parts);
    }

    /**
     * @return list<array{string}|array{null, string}> a part of the date, or a text
     */
    public static function parts(string $option): array
    {
        /** @var list<array{string}|array{null, string}> */
        return json_decode($option, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<array{string}|array{null, string}> $parts
     * @return list<array{string}|array{null, string}>
     */
    private static function text(array $parts, string $text): array
    {
        $last = array_key_last($parts);

        if ($last !== null && $parts[$last][0] === null) {
            $parts[$last] = [null, $parts[$last][1] . $text];

            return $parts;
        }

        return $text === '' ? $parts : [...$parts, [null, $text]];
    }

    /** @param list<array{string}|array{null, string}> $parts */
    private static function option(array $parts): string
    {
        return $parts === [] ? throw new InvalidArgumentException('An empty format.') : json_encode($parts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
