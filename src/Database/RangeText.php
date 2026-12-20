<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Database;

use DateTimeImmutable;
use DateTimeZone;
use EugeneErg\Preparer\Enum\Bounds;
use EugeneErg\Preparer\Expression\RangeOf;
use EugeneErg\Preparer\MultiRange;
use EugeneErg\Preparer\Range;
use EugeneErg\Preparer\Schema\TypeKind;
use UnexpectedValueException;

/**
 * A range as a database gives it, as a Range (docs/ranges.md): PostgreSQL's text — [1,4), (,"2026-01-02
 * 00:00:00"], empty — or MySQL's JSON value of ours — {"lower": 1, "upper": 4, "bounds": "[)"}, "empty".
 *
 * @internal
 */
final class RangeText
{
    /**
     * A multirange as the databases give it: PostgreSQL's {[1,3),[5,8)}, MySQL's JSON array of ranges.
     */
    public static function decodeMulti(string $text, RangeOf $of): MultiRange
    {
        $text = trim($text);
        $pattern = str_starts_with($text, '[')
            ? '/\{[^{}]*\}/'
            : '/[\[(](?:"(?:[^"\\\\]|\\\\.)*"|[^,\])])*,(?:"(?:[^"\\\\]|\\\\.)*"|[^\])])*[\])]/';
        preg_match_all($pattern, $text, $m);

        return MultiRange::of(...array_map(static fn (string $range): Range => self::decode($range, $of), $m[0]));
    }

    public static function decode(string $text, RangeOf $of): Range
    {
        $text = trim($text);

        if ($text === 'empty' || $text === '"empty"') {
            return Range::empty();
        }

        if (str_starts_with($text, '{')) {
            // the digits of a number kept: as a string, before json_decode reads it as a float
            $data = json_decode((string) preg_replace('/(?<=: )(-?\d+(?:\.\d+)?(?:[eE][-+]?\d+)?)(?=[,}])/', '"$1"', $text), true);

            if (!is_array($data) || !is_string($data['bounds'] ?? null)) {
                throw new UnexpectedValueException('Not a range: ' . $text);
            }

            return Range::of(self::end($data['lower'] ?? null, $of, true), self::end($data['upper'] ?? null, $of, true), Bounds::from($data['bounds']));
        }

        if (preg_match('/^([\[(])("(?:[^"\\\\]|\\\\.)*"|[^,]*),("(?:[^"\\\\]|\\\\.)*"|[^\])]*)([\])])$/', $text, $m) !== 1) {
            throw new UnexpectedValueException('Not a range: ' . $text);
        }

        $unquote = static fn (string $end): ?string => $end === '' ? null : (str_starts_with($end, '"') ? stripcslashes(substr($end, 1, -1)) : $end);

        return Range::of(self::end($unquote($m[2]), $of, false), self::end($unquote($m[3]), $of, false), Bounds::from($m[1] . $m[4]));
    }

    private static function end(mixed $end, RangeOf $of, bool $json): int|string|DateTimeImmutable|null
    {
        if ($end === null) {
            return null;
        }

        $end = is_scalar($end) ? (string) $end : throw new UnexpectedValueException('Not an end of a range.');

        return match ($of->element->kind) {
            TypeKind::Integer => (int) $end,
            TypeKind::Decimal => $of->element->unscaled() ? Types::trimmed($end) : $end,
            // MySQL keeps a moment as seconds since 1970: in PHP's own zone, as other dates
            default => $json && $of->element->timeZone
                ? (new DateTimeImmutable('@' . $end))->setTimezone(new DateTimeZone(date_default_timezone_get()))
                : new DateTimeImmutable($end),
        };
    }
}
