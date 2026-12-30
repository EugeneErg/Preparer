<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Value;

use EugeneErg\Preparer\Expression\CasesOf;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\ArrayOf;
use UnexpectedValueException;

/**
 * An array as the driver gives it to a PHP list (docs/arrays.md): PostgreSQL's text {1,"a b",NULL}, MySQL's
 * JSON [1, "a b", null]. Numbers of JSON are read as their digits, never through a float.
 *
 * @internal
 */
final class ArrayText
{
    /** @return list<mixed> */
    public static function decode(string $text, ArrayOf $of): array
    {
        $text = trim($text);
        // JSON is [ …; PostgreSQL's text {…}, or [1:2]={…} when it numbers from elsewhere than 1
        $items = str_starts_with($text, '[') && preg_match('/^\[-?\d+:-?\d+\]/', $text) !== 1 ? self::json($text) : self::postgres($text);
        $type = $of->elementType();

        if ($of->nested()) {
            // the inner arrays came with the JSON, or a matrix's rows with its text: one level down
            return array_map(static fn (mixed $item): ?array => match (true) {
                $item === null => null,
                is_array($item) => self::decode((string) json_encode($item), $of->inner()),
                default => throw new UnexpectedValueException('An element of an array of arrays is not an array.'),
            }, $items);
        }

        if (array_filter($items, static fn (mixed $i): bool => is_array($i)) !== []) {
            throw new UnexpectedValueException('A matrix (an array of more dimensions) in a column read as an array: declare it as one (docs/arrays.md).');
        }

        return array_map(static fn (mixed $item): mixed => $item === null ? null : match ($type) {
            SqlType::Integer, SqlType::String => $of->element->cases !== null && is_scalar($item) ? CasesOf::read($of->element, $item, 'an element')
                : ($type === SqlType::Integer ? (int) $item : (is_scalar($item) ? (string) $item : throw new UnexpectedValueException('An array element is not a value of the array\'s type.'))),
            SqlType::Numeric => $of->element->unscaled() ? Types::trimmed(is_scalar($item) ? (string) $item : '') : (string) $item,
            SqlType::Float => (float) $item,
            SqlType::Boolean => is_bool($item) ? $item : in_array($item, ['t', 'true', '1'], true),
            // an interval is its number in queries (docs/arrays.md): months, microseconds, or a mixed one's code
            SqlType::Months => Intervals::months((int) $item),
            SqlType::Duration => Intervals::duration((int) $item),
            SqlType::Interval => Intervals::mixed((string) $item),
            // MySQL keeps a moment as seconds since 1970 (docs/arrays.md): in PHP's own zone, as other dates
            SqlType::DateTime => is_numeric($item)
                ? (new \DateTimeImmutable('@' . $item))->setTimezone(new \DateTimeZone(date_default_timezone_get()))
                : new \DateTimeImmutable((string) $item),
            default => is_scalar($item) ? (string) $item : throw new UnexpectedValueException('An array element is not a value of the array\'s type.'),
        }, $items);
    }

    /** @return list<mixed> rows of a matrix as lists */
    private static function postgres(string $text): array
    {
        // [0:2]={…}, [1:2][0:1]={{…}}: an array whose numbering does not start at 1; its elements are the same
        $text = (string) preg_replace('/^(?:\[[^\]]*\])+=/', '', $text);

        if (!str_starts_with($text, '{') || !str_ends_with($text, '}')) {
            throw new UnexpectedValueException('Not an array: ' . $text);
        }

        $i = 0;
        $items = self::braces($text, $i);

        return $i === strlen($text) ? $items : throw new UnexpectedValueException('Not an array: ' . $text);
    }

    /**
     * {…} from $i: its items — "quoted", NULL, bare, or {…} of a dimension more; $i is left after it.
     *
     * @return list<mixed>
     */
    private static function braces(string $text, int &$i): array
    {
        $items = [];
        $length = strlen($text);
        ++$i; // {

        while ($i < $length && $text[$i] !== '}') {
            if ($text[$i] === '{') {
                $items[] = self::braces($text, $i);
            } elseif ($text[$i] === '"') {
                $value = '';

                for (++$i; $i < $length && $text[$i] !== '"'; ++$i) {
                    $value .= $text[$i] === '\\' ? $text[++$i] : $text[$i];
                }

                $items[] = $value;
                ++$i; // the quote
            } else {
                $end = strcspn($text, ',}', $i);
                $token = substr($text, $i, $end);
                $items[] = strtoupper($token) === 'NULL' ? null : $token;
                $i += $end;
            }

            if ($i < $length && $text[$i] === ',') {
                ++$i;
            }
        }

        ++$i; // }

        return $items;
    }

    /** @return list<mixed> */
    private static function json(string $text): array
    {
        // numbers as their digits: a decimal of JSON would lose them in a float
        $quoted = (string) preg_replace_callback(
            '/"(?:[^"\\\\]|\\\\.)*"|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?/',
            static fn (array $m): string => $m[0][0] === '"' ? $m[0] : '"' . $m[0] . '"',
            $text,
        );
        $items = json_decode($quoted, true, 512, JSON_THROW_ON_ERROR);

        return is_array($items) && array_is_list($items) ? $items : throw new UnexpectedValueException('Not a JSON array: ' . $text);
    }
}
