<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Database;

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
        $items = str_starts_with($text, '[') ? self::json($text) : self::postgres($text);
        $type = $of->elementType();

        if ($of->nested()) {
            // the inner arrays came with the JSON: the same decoding, one level down
            return array_map(static fn (mixed $item): ?array => match (true) {
                $item === null => null,
                is_array($item) => self::decode((string) json_encode($item), $of->inner()),
                default => throw new UnexpectedValueException('An element of an array of arrays is not an array.'),
            }, $items);
        }

        return array_map(static fn (mixed $item): mixed => $item === null ? null : match ($type) {
            SqlType::Integer => (int) $item,
            SqlType::Numeric => (string) $item,
            SqlType::Float => (float) $item,
            SqlType::Boolean => is_bool($item) ? $item : in_array($item, ['t', 'true', '1'], true),
            // MySQL keeps a moment as seconds since 1970 (docs/arrays.md): in PHP's own zone, as other dates
            SqlType::DateTime => is_numeric($item)
                ? (new \DateTimeImmutable('@' . $item))->setTimezone(new \DateTimeZone(date_default_timezone_get()))
                : new \DateTimeImmutable((string) $item),
            default => is_scalar($item) ? (string) $item : throw new UnexpectedValueException('An array element is not a value of the array\'s type.'),
        }, $items);
    }

    /** @return list<string|null> */
    private static function postgres(string $text): array
    {
        // [0:2]={…}: an array whose numbering does not start at 1; its elements are the same
        $text = (string) preg_replace('/^\[[^\]]*\]=/', '', $text);

        if (!str_starts_with($text, '{') || !str_ends_with($text, '}')) {
            throw new UnexpectedValueException('Not an array: ' . $text);
        }

        $body = substr($text, 1, -1);

        if (str_contains($body, '{')) {
            throw new UnexpectedValueException('A matrix (an array of more dimensions) in a column read as an array: declare it as one (docs/arrays.md).');
        }

        $items = [];
        $length = strlen($body);
        $i = 0;

        while ($i < $length) {
            if ($body[$i] === '"') {
                $value = '';

                for (++$i; $i < $length && $body[$i] !== '"'; ++$i) {
                    $value .= $body[$i] === '\\' ? $body[++$i] : $body[$i];
                }

                $items[] = $value;
                $i += 2; // the quote and the comma
                continue;
            }

            $end = strpos($body, ',', $i);
            $token = $end === false ? substr($body, $i) : substr($body, $i, $end - $i);
            $items[] = strtoupper($token) === 'NULL' ? null : $token;
            $i = $end === false ? $length : $end + 1;
        }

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
